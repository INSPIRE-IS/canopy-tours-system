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
