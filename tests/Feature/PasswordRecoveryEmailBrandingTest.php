<?php

namespace Tests\Feature;

use App\Mail\PasswordSetupMail;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\MailConfigurationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordRecoveryEmailBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_recovery_mail_has_correct_subject_preheader_and_branding(): void
    {
        $user = User::factory()->create([
            'name' => 'Pastor Emmanuel',
            'email' => 'pastor@church.example',
        ]);

        $actionUrl = 'https://soundmix.live/reset-password/sample-token-12345';
        $mail = new PasswordSetupMail(
            user: $user,
            actionUrl: $actionUrl,
            isInitialSetup: false
        );

        // Subject check
        $envelope = $mail->envelope();
        $this->assertSame('Reset your SoundMix password', $envelope->subject);

        $html = $mail->render();

        // Brand and typography checks
        $this->assertStringContainsString('Sound', $html);
        $this->assertStringContainsString('Mix', $html);
        $this->assertStringContainsString('Live', $html);
        $this->assertStringContainsString('Reset Your Password', $html);
        $this->assertStringContainsString('Reset Password', $html);
        $this->assertStringContainsString('Pastor Emmanuel', $html);
        $this->assertStringContainsString('SoundMix Live', $html);

        // Preheader check
        $this->assertStringContainsString('SoundMix Live account password', $html);

        // Headline check
        $this->assertStringContainsString('Reset Your Password', $html);

        // Greeting and explanation
        $this->assertStringContainsString('Hello Pastor Emmanuel', $html);
        $this->assertStringContainsString('We received a request to reset your SoundMix Live account password.', $html);
        $this->assertStringContainsString('Reset Password', $html);

        // Expiry and security notice
        $this->assertStringContainsString('expires in 60 minutes and can only be used once', $html);
        $this->assertStringContainsString('no action is required and your account remains safe', $html);

        // Fallback URL container
        $this->assertStringContainsString("If you're having trouble clicking the button, copy and paste this URL into your web browser:", $html);
        $this->assertStringContainsString('word-break: break-all', $html);
        $this->assertStringContainsString($actionUrl, $html);

        // Security check: No unsubscribe link on password recovery
        $this->assertStringNotContainsString('Unsubscribe', $html);

        // Plaintext alternative check
        $text = view('emails.password-setup-text', [
            'user' => $user,
            'actionUrl' => $actionUrl,
            'isInitialSetup' => false,
            'expiresInMinutes' => 60,
        ])->render();

        $this->assertStringContainsString('SOUNDMIX LIVE', $text);
        $this->assertStringContainsString('Reset Your Password', $text);
        $this->assertStringContainsString('Pastor Emmanuel', $text);
        $this->assertStringContainsString($actionUrl, $text);
        $this->assertStringContainsString('expires in 60 minutes and can only be used once', $text);
        $this->assertStringNotContainsString('<html>', $text);
        $this->assertStringNotContainsString('<div', $text);
        $this->assertStringNotContainsString('Unsubscribe', $text);
    }

    public function test_initial_password_setup_subject_and_headline(): void
    {
        $user = User::factory()->create([
            'name' => 'Audio Engineer David',
            'email' => 'david@studio.example',
        ]);

        $actionUrl = 'https://soundmix.live/reset-password/initial-token-67890';
        $mail = new PasswordSetupMail(
            user: $user,
            actionUrl: $actionUrl,
            isInitialSetup: true
        );

        $envelope = $mail->envelope();
        $this->assertSame('Set up your SoundMix password', $envelope->subject);

        $html = $mail->render();
        $this->assertStringContainsString('Set Up Your Password', $html);
        $this->assertStringContainsString('Set Password', $html);
        $this->assertStringContainsString('Audio Engineer David', $html);
    }

    public function test_gmail_smtp_alignment_prevents_spoofing_and_sets_soundmix_live_display_name(): void
    {
        SiteSetting::putValue(SiteSetting::KEY_MAIL_ENABLED, '1');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_MAILER, 'smtp');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_HOST, 'smtp.gmail.com');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_PORT, '587');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_USERNAME, 'smartpaproject@gmail.com');
        SiteSetting::putMailPassword('secret-app-password');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_FROM_ADDRESS, 'support@soundmixlive.com');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_FROM_NAME, 'Sound Mix Live');
        SiteSetting::putValue(SiteSetting::KEY_MAIL_REPLY_TO, 'admin@soundmix.live');

        $service = app(MailConfigurationService::class);
        $service->apply();

        // Verify mail configuration is safely aligned
        $this->assertSame('support@soundmixlive.com', config('mail.from.address'));
        $this->assertSame('Sound Mix Live', config('mail.from.name'));
        $this->assertSame('admin@soundmix.live', config('mail.reply_to.address'));

        // Verify mailable
        $user = User::factory()->create(['email' => 'test@example.com']);
        $mail = new PasswordSetupMail($user, 'https://soundmix.live/reset-password/abc');
        $envelope = $mail->envelope();

        $this->assertSame('no-reply@soundmix.live', $envelope->from->address);
        $this->assertSame('SoundMix Security', $envelope->from->name);
        $this->assertNotEmpty($envelope->replyTo);
        $this->assertSame('support@soundmix.live', $envelope->replyTo[0]->address);
    }
}
