<?php

use App\Models\HelpAnswer;
use App\Models\HelpQuestion;

test('help seeder persists current baseline articles idempotently', function () {
    $this->artisan('seed:help-questions', ['--with-samples' => true])
        ->assertSuccessful();

    $questionCount = HelpQuestion::count();
    $expiryQuestion = HelpQuestion::where('question', 'Why do unpaid online bookings expire?')->firstOrFail();

    expect(HelpAnswer::where('help_question_id', $expiryQuestion->id)->value('answer'))
        ->toContain('15 minutes')
        ->toContain('configured per site in hours');

    $verificationQuestion = HelpQuestion::where('question', 'How do I troubleshoot PayFast booking verification?')->firstOrFail();
    expect(HelpAnswer::where('help_question_id', $verificationQuestion->id)->value('answer'))
        ->toContain('FROM payfast_verification_attempts', 'WHERE team_id = 3');

    $this->artisan('seed:help-questions', ['--with-samples' => true])
        ->assertSuccessful();

    expect(HelpQuestion::count())->toBe($questionCount);
});
