<?php

use App\Console\Commands\SeedHelpQuestions;

function seededHelpQuestions(): array
{
    $method = new ReflectionMethod(SeedHelpQuestions::class, 'sampleQuestions');

    return $method->invoke(new SeedHelpQuestions);
}

function seededHelpQuestion(string $question): array
{
    return collect(seededHelpQuestions())->firstWhere('question', $question) ?? [];
}

test('maintained help articles have unique category and question keys', function () {
    $questions = collect(seededHelpQuestions());
    $keys = $questions->map(fn (array $item) => $item['category'].'|'.$item['question']);

    expect($keys->unique()->count())->toBe($keys->count());
});

test('public booking help documents the two stage expiry lifecycle', function () {
    $article = seededHelpQuestion('Why do unpaid online bookings expire?');

    expect($article)
        ->not->toBeEmpty()
        ->and($article['business_rules'])->toContain('15 minutes')
        ->and($article['business_rules'])->toContain('configured per site in hours')
        ->and($article['business_rules'])->toContain('A value of 0 means unpaid frontend bookings never expire automatically')
        ->and($article['business_rules'])->toContain('does not create a customer, booking, invoice, or payment record');
});

test('PayFast help explains unconfirmed payments and keeps verification SQL in admin help', function () {
    $staff = seededHelpQuestion('Why is a PayFast booking payment still unconfirmed?');
    $admin = seededHelpQuestion('How do I troubleshoot PayFast booking verification?');

    expect($staff['category'])->toBe('Bookings - Payments')
        ->and($staff['business_rules'])->toContain('no verification job is started', 'five minutes')
        ->and($admin['category'])->toBe('System / Settings')
        ->and($admin['examples'])->toContain('FROM payfast_verification_attempts', 'WHERE team_id = 3');
});

test('help articles distinguish current public features from legacy or external features', function () {
    $allText = collect(seededHelpQuestions())
        ->map(fn (array $item) => implode(' ', array_filter($item, 'is_string')))
        ->implode("\n");

    expect($allText)
        ->not->toContain('must be set to Bookable/Gift/Both')
        ->not->toContain('Voucher codes apply at checkout')
        ->and(seededHelpQuestion('How does slot funneling work?'))->not->toBeEmpty()
        ->and(seededHelpQuestion('What does GA4 purchase tracking include?'))->not->toBeEmpty();
});

test('promotion help documents multi-season and time-slot date rules', function () {
    $article = seededHelpQuestion('How do booking dates vs activity dates work for promos?');

    expect($article)
        ->not->toBeEmpty()
        ->and($article['business_rules'])->toContain('span multiple eligible seasons')
        ->and($article['business_rules'])->toContain('Time-slot promotions remain restricted to their selected season');
});

test('promotion help documents paired child percentage and Rand rules', function () {
    $article = seededHelpQuestion('Varied child promotion (how does it apply)?');

    expect($article)
        ->not->toBeEmpty()
        ->and($article['business_rules'])->toContain('One discounted child per adult')
        ->and($article['business_rules'])->toContain('percentage or a fixed Rand amount')
        ->and($article['examples'])->toContain('1 adult + 2 children discounts one child');
});

test('site onboarding distinguishes PayFast review from checkout failure and keeps operator checks internal', function () {
    $mail = seededHelpQuestion('How do I set up PayFast success and review emails for staff?');
    $operator = seededHelpQuestion('Which PayFast check should I use for checkout errors or missing transactions?');

    expect($mail['category'])->toBe('Sites (Teams)')
        ->and($mail['is_internal'])->toBeTrue()
        ->and($mail['where'])->toContain('PayFast Gateway', 'Staff payment notification email (optional)')
        ->and($mail['business_rules'])->toContain('PayFast payment confirmed', 'PayFast review needed', 'blank', 'no verification job')
        ->and($operator['is_internal'])->toBeTrue()
        ->and($operator['category'])->toBe('System / Settings')
        ->and($operator['business_rules'])->toContain('payfast:check-checkout', 'payfast:reconcile', 'passphrase');
});

test('booking help differentiates existing credit, a refund and a hold from new receipts', function () {
    expect(seededHelpQuestion('How do I apply booking credit to an unpaid extra?')['examples'])->toContain('R2,400', 'R1,200', 'R0')
        ->and(seededHelpQuestion('How do I split a booking credit between an extra and a refund?')['business_rules'])->toContain('booking refund first', 'Additional Amount refund')
        ->and(seededHelpQuestion('How do I keep an unpaid booking while waiting for EFT?')['business_rules'])->toContain('Hold for EFT', 'No auto-expiry', 'SAST')
        ->and(seededHelpQuestion('How are payment totals calculated in the Payments report?')['business_rules'])->toContain('Credit allocation', 'R0.00');
});

test('help covers consent records, photo refusal and online voucher sales by payment date', function () {
    expect(seededHelpQuestion('Who can sign for a child and how do we use a school consent record?')['business_rules'])->toContain('Use a school consent record', 'separately')
        ->and(seededHelpQuestion('What if a guest declines photo or video consent?')['business_rules'])->toContain('staff alert', 'promotional use')
        ->and(seededHelpQuestion('How do I find gift vouchers sold online?')['business_rules'])->toContain('payment date', 'Redemption')
        ->and(seededHelpQuestion('Which reports are available right now?')['business_rules'])->toContain('Online Gift Voucher Sales');
});

test('staff help explains board freshness and navigating during a refresh', function () {
    $article = seededHelpQuestion('How do I know the bookings board is up to date when I change dates?');

    expect($article['is_internal'])->toBeTrue()
        ->and($article['where'])->toContain('Last checked')
        ->and($article['business_rules'])->toContain('20 seconds', 'SAST', 'restart the timer', 'keeps your selected date')
        ->and($article['examples'])->toContain('Retry', 'last places');
});
