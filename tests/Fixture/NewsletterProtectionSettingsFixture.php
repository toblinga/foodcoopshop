<?php
declare(strict_types=1);

namespace App\Test\Fixture;

/**
 * Anmeldeschutz der Newsletter-Anmeldung: leer, damit Tests sich nicht gegenseitig beeinflussen.
 */
class NewsletterProtectionSettingsFixture extends AppFixture
{
    public string $table = 'fcs_newsletter_protection_settings';
}
