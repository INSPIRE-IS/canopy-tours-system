<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\Gateway;
use App\Models\GatewayConfig;
use App\Models\GatewayLog;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

class ReconcilePayfastBooking extends Command
{
    protected $signature = 'payfast:reconcile
        {--team= : Site ID}
        {--reference= : Booking reference, e.g. REF-JZBYVJ}
        {--from= : Start date (YYYY-MM-DD)}
        {--to= : End date (YYYY-MM-DD)}';
    // php artisan payfast:reconcile --team=3 --reference=REF-JZBYVJ --from=2026-12-17 --to=2026-12-18

    protected $description = 'Read live PayFast transaction history and reconcile one booking without changing it';

    private const HISTORY_URL = 'https://api.payfast.co.za/transactions/history';

    public function handle(): int
    {
        if (! app()->environment('production') || config('app.env') !== 'production') {
            $this->error('This read-only command is restricted to APP_ENV=production.');

            return self::FAILURE;
        }

        $input = Validator::make($this->options(), [
            'team' => ['required', 'integer', 'min:1'],
            'reference' => ['required', 'regex:/\A[A-Za-z0-9-]{1,100}\z/'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($input->fails()) {
            $this->error($input->errors()->first());

            return self::INVALID;
        }

        ['team' => $teamId, 'reference' => $reference, 'from' => $from, 'to' => $to] = $input->validated();
        $booking = Booking::withTrashed()->where('team_id', $teamId)->where('reference', $reference)->first();
        $gatewayId = Gateway::where('name', 'PayFast')->value('id');
        if (! $booking || ! $gatewayId) {
            $this->error('Unable to verify: no booking for that reference and site, or PayFast gateway not found.');

            return self::FAILURE;
        }

        $attempts = GatewayLog::where('gateway_id', $gatewayId)
            ->where('team_id', $teamId)
            ->where('booking_id', $booking->id)
            ->where('event', 'submit')
            ->whereNotNull('m_payment_id')
            ->get(['m_payment_id', 'amount_gross'])
            ->filter(fn(GatewayLog $attempt) => filled($attempt->m_payment_id))
            ->groupBy('m_payment_id');

        if ($attempts->isEmpty()) {
            $this->error('Unable to verify: no original PayFast checkout references are recorded for this booking.');

            return self::FAILURE;
        }

        $config = GatewayConfig::where('gateway_id', $gatewayId)->where('team_id', $teamId)->first();
        $logContext = ['team_id' => (int) $teamId, 'booking_id' => $booking->id];
        if (! $config) {
            Log::warning('PayFast reconciliation stopped before API request', $logContext + ['issues' => ['site_config_missing']]);
            $this->error('Unable to verify: this site has no PayFast gateway configuration.');

            return self::FAILURE;
        }

        $credentials = $config->config;
        $merchantId = (string) ($credentials['merchant_id'] ?? '');
        $passphrase = (string) ($credentials['passphrase'] ?? '');
        $issues = [];
        if ($config->is_sandbox !== false) {
            $issues['not_live'] = 'The site PayFast gateway is not set to live mode.';
        }
        if (! preg_match('/\A[0-9]{8}\z/', $merchantId)) {
            $issues['invalid_merchant_id'] = 'The site Merchant ID is missing or is not exactly eight digits.';
        }
        if (trim($passphrase) === '') {
            $issues['missing_passphrase'] = 'The site PayFast Passphrase is blank.';
        }
        if ($issues !== []) {
            Log::warning('PayFast reconciliation stopped before API request', $logContext + [
                'gateway_config_id' => $config->id,
                'issues' => array_keys($issues),
            ]);
            $this->error('Unable to verify: no request was sent to PayFast.');
            foreach ($issues as $issue) {
                $this->line('- ' . $issue);
            }

            return self::FAILURE;
        }

        try {
            $matches = $this->findPayments($merchantId, $passphrase, $from, $to, $attempts->keys()->map(fn($key) => (string) $key)->all());
        } catch (ConnectionException) {
            Log::warning('PayFast reconciliation could not connect', $logContext);
            $this->error('Unable to verify: could not connect to PayFast.');

            return self::FAILURE;
        } catch (RuntimeException $exception) {
            Log::warning('PayFast reconciliation did not complete', $logContext);
            $this->error('Unable to verify: ' . $exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Booking $reference | site $teamId | $from to $to");
        if ($matches === []) {
            $this->warn('Not found: no funds-received entry matched an original checkout reference in this period.');

            return self::SUCCESS;
        }

        if (count($matches) > 1) {
            $this->warn('More than one funds-received entry matched; review each entry before drawing a conclusion.');
        }

        $rows = [];
        foreach ($matches as $row) {
            $originalAmounts = $attempts[$row['M Payment ID']]->pluck('amount_gross')->filter()->unique()->values();
            $gross = $this->formatAmount($row['Gross']);
            $result = match (true) {
                $originalAmounts->isEmpty() => 'Checkout amount unavailable',
                $row['Currency'] !== 'ZAR', $gross === null,
                ! $originalAmounts->contains(fn($amount) => $this->formatAmount($amount) === $gross) => 'Amount or currency mismatch',
                default => 'Matched funds received',
            };
            $rows[] = array_map(fn($value) => OutputFormatter::escape(preg_replace('/[[:cntrl:]]/', '', $value)), [
                $row['Date'],
                $row['M Payment ID'],
                $row['PF Payment ID'],
                $row['Currency'],
                $row['Gross'],
                $originalAmounts->implode(' / '),
                $result,
            ]);
        }

        $this->table(['PayFast date', 'Checkout reference', 'PayFast ID', 'Currency', 'Gross', 'Checkout amount', 'Result'], $rows);

        return self::SUCCESS;
    }

    private function findPayments(string $merchantId, string $passphrase, string $from, string $to, array $references): array
    {
        $matches = [];
        $limit = 1000;
        for ($page = 0; $page < 20; $page++) {
            $query = ['from' => $from, 'to' => $to, 'limit' => $limit];
            if ($page > 0) {
                $query['offset'] = $page * $limit;
            }
            $headers = [
                'merchant-id' => $merchantId,
                'version' => 'v1',
                'timestamp' => now('Africa/Johannesburg')->format('Y-m-d\TH:i:sP'),
            ];
            // PayFast's REST API signs sorted parameters, unlike its checkout form.
            $parameters = $headers + $query + ['passphrase' => $passphrase];
            ksort($parameters, SORT_STRING);
            $headers['signature'] = md5(http_build_query($parameters, '', '&', PHP_QUERY_RFC1738));

            $response = Http::withHeaders($headers)->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)->timeout(20)->get(self::HISTORY_URL, $query);
            if (! $response->successful()) {
                throw new RuntimeException('PayFast transaction history returned HTTP ' . $response->status() . '.');
            }

            $csv = $response->json('response') ?? $response->json('data.response') ?? $response->body();
            $rows = $this->parseHistory($csv);
            foreach ($rows as $row) {
                if (
                    in_array($row['M Payment ID'], $references, true)
                    && $row['Type'] === 'FUNDS_RECEIVED' && $row['Sign'] === 'CREDIT'
                ) {
                    $matches[] = $row;
                }
            }

            if (count($rows) < $limit) {
                return $matches;
            }
        }

        throw new RuntimeException('PayFast returned too many history entries. Try a narrower date range.');
    }

    private function parseHistory($csv): array
    {
        if (! is_string($csv)) {
            throw new RuntimeException('PayFast returned an unrecognised transaction history response.');
        }

        $stream = fopen('php://memory', 'r+');
        try {
            fwrite($stream, preg_replace('/\A\xEF\xBB\xBF/', '', $csv));
            rewind($stream);
            $header = fgetcsv($stream, 0, ',', '"', '');
            $required = ['Date', 'Type', 'Sign', 'Currency', 'Gross', 'M Payment ID', 'PF Payment ID'];
            if (! $header || array_diff($required, $header)) {
                throw new RuntimeException('PayFast returned an unrecognised transaction history response.');
            }

            $rows = [];
            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if (count($row) !== count($header)) {
                    throw new RuntimeException('PayFast returned an incomplete transaction history row.');
                }
                $rows[] = array_intersect_key(array_combine($header, $row), array_flip($required));
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private function formatAmount($amount): ?string
    {
        return preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', (string) $amount)
            ? number_format((float) $amount, 2, '.', '')
            : null;
    }
}
