<?php
declare(strict_types=1);

namespace App\Test\Fixture;

/**
 * Anmeldeschutz der Newsletter-Anmeldung: leer, damit Tests sich nicht gegenseitig beeinflussen.
 */
class NewsletterCaptchaUsedFixture extends AppFixture
{
    public string $table = 'fcs_newsletter_captcha_used';
}
