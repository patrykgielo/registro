<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\TemplateKey;
use App\Models\EmailTemplate;
use App\Services\Email\EmailService;
use Illuminate\Console\Command;

/**
 * Test Email Command
 *
 * Tests the email system by sending test emails from all available templates.
 * Useful for verifying SMTP configuration and template rendering.
 *
 * Deliberately sent WITHOUT branding (no `organization` passed to
 * sendFromTemplate()) — a dev/operator tool with no `--tenant` option, testing
 * raw template rendering across every key, not one tenant's own email.
 */
class TestEmail extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'email:test
                            {--to= : Recipient email address}
                            {--template= : Specific template key to test (optional)}
                            {--language=pl : Language code (pl or en)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Test email sending system with all or specific templates';

    /**
     * Execute the console command.
     */
    public function handle(EmailService $emailService): int
    {
        $to = $this->option('to');
        $templateKey = $this->option('template');
        $language = $this->option('language') ?? 'pl';

        // Validate recipient email
        if (! $to) {
            $this->error('❌ Recipient email is required. Use --to=email@example.com');

            return self::FAILURE;
        }

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error("❌ Invalid email address: {$to}");

            return self::FAILURE;
        }

        $this->info('📧 Testing email system...');
        $this->info("   Recipient: {$to}");
        $this->info("   Language: {$language}");
        $this->newLine();

        // Test specific template or all templates
        if ($templateKey) {
            return $this->testSingleTemplate($emailService, $templateKey, $language, $to);
        }

        return $this->testAllTemplates($emailService, $language, $to);
    }

    /**
     * Test a single template.
     */
    private function testSingleTemplate(
        EmailService $emailService,
        string $templateKey,
        string $language,
        string $to
    ): int {
        $this->info("Testing template: {$templateKey} ({$language})");

        try {
            $data = $this->getTestData($templateKey);

            $emailSend = $emailService->sendFromTemplate(
                $templateKey,
                $language,
                $to,
                $data,
                ['test' => true, 'command' => 'email:test']
            );

            if ($emailSend->isSent()) {
                $this->info("✅ Template '{$templateKey}' sent successfully!");
                $this->info("   Email Send ID: {$emailSend->id}");
                $this->info("   Subject: {$emailSend->subject}");

                return self::SUCCESS;
            } else {
                $this->error("❌ Template '{$templateKey}' failed to send.");
                $this->error("   Error: {$emailSend->error_message}");

                return self::FAILURE;
            }
        } catch (\Exception $e) {
            $this->error("❌ Error: {$e->getMessage()}");

            return self::FAILURE;
        }
    }

    /**
     * Test all available templates.
     */
    private function testAllTemplates(
        EmailService $emailService,
        string $language,
        string $to
    ): int {
        $templates = EmailTemplate::where('language', $language)
            ->where('active', true)
            ->get();

        if ($templates->isEmpty()) {
            $this->warn("⚠️  No active templates found for language: {$language}");

            return self::FAILURE;
        }

        $this->info("Found {$templates->count()} active templates for language '{$language}'");
        $this->newLine();

        $successCount = 0;
        $failureCount = 0;

        foreach ($templates as $template) {
            $this->info("Testing: {$template->key}");

            try {
                $data = $this->getTestData($template->key);

                $emailSend = $emailService->sendFromTemplate(
                    $template->key,
                    $language,
                    $to,
                    $data,
                    ['test' => true, 'command' => 'email:test']
                );

                if ($emailSend->isSent()) {
                    $this->info("  ✅ Sent successfully (ID: {$emailSend->id})");
                    $successCount++;
                } else {
                    $this->error("  ❌ Failed: {$emailSend->error_message}");
                    $failureCount++;
                }
            } catch (\Exception $e) {
                $this->error("  ❌ Error: {$e->getMessage()}");
                $failureCount++;
            }

            $this->newLine();
        }

        // Summary
        $this->info('📊 Test Results:');
        $this->info("   ✅ Successful: {$successCount}");
        $this->info("   ❌ Failed: {$failureCount}");
        $this->info('   📧 Total: '.($successCount + $failureCount));

        return $failureCount === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Get test data for a specific template.
     */
    private function getTestData(string $templateKey): array
    {
        // Common data for all templates
        $baseData = [
            'app_name' => app(\App\Support\Settings\SettingsManager::class)->appName(),
            'user_name' => 'Test User',
            'customer_name' => 'Test Customer',
        ];

        // Template-specific data
        $specificData = match ($templateKey) {
            TemplateKey::USER_REGISTERED->value => [
                'user_email' => $this->option('to'),
            ],
            TemplateKey::PASSWORD_RESET->value => [
                'reset_url' => url('/password/reset/test-token'),
                'token' => 'test-token-123',
            ],
            TemplateKey::SUPER_ADMIN_PASSWORD_RESET->value => [
                'account_email' => 'owner@example.com',
                'reset_at' => now()->format('d.m.Y H:i'),
                'ip_address' => '203.0.113.10',
                'reset_url' => url('/password/reset'),
            ],
            TemplateKey::APPOINTMENT_CREATED->value, TemplateKey::APPOINTMENT_RESCHEDULED->value, TemplateKey::APPOINTMENT_CANCELLED->value => [
                'service_name' => 'Premium Car Detailing',
                'appointment_date' => now()->addDays(3)->format('Y-m-d'),
                'appointment_time' => '14:00',
                'location_address' => 'ul. Testowa 123, Warszawa',
                'old_date' => now()->addDays(2)->format('Y-m-d H:i'),
                'new_date' => now()->addDays(3)->format('Y-m-d H:i'),
                'who_changed' => 'staff',
                'reason' => 'Test cancellation reason',
            ],
            TemplateKey::APPOINTMENT_REMINDER_24H->value, TemplateKey::APPOINTMENT_REMINDER_2H->value => [
                'service_name' => 'Premium Car Detailing',
                'appointment_date' => now()->addDay()->format('Y-m-d'),
                'appointment_time' => '14:00',
            ],
            TemplateKey::APPOINTMENT_FOLLOWUP->value => [
                'service_name' => 'Premium Car Detailing',
                'review_url' => url('/reviews/create?test=1'),
            ],
            default => [],
        };

        return array_merge($baseData, $specificData);
    }
}
