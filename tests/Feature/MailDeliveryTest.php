<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Outbound email is written as an HTML document. What matters is the type
 * declared on the part that leaves: through Mail::raw() the message is
 * labelled text/plain and clients show the markup as source instead of
 * rendering it, which is how a member ends up reading `<!doctype html>`.
 *
 * The array transport is swapped in so the assertion runs against the real
 * Symfony message rather than a fake that records only the call.
 */
class MailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private ArrayTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::where('key', 'mail.enabled')->update(['value' => '1']);
        Setting::where('key', 'mail.host')->update(['value' => 'smtp.example.test']);
        Setting::where('key', 'mail.username')->update(['value' => 'smtp@example.test']);
        Setting::where('key', 'mail.from_address')->update(['value' => 'noreply@africanolympiads.com']);
        Setting::where('key', 'mail.from_name')->update(['value' => 'OurMonie']);

        $this->transport = new ArrayTransport;
        $mailer = new Mailer('array', $this->app['view'], $this->transport);
        // MailManager normally does this from config; the swap bypasses it.
        $mailer->alwaysFrom('noreply@africanolympiads.com', 'OurMonie');
        Mail::swap($mailer);
    }

    public function test_html_mail_is_declared_html_and_renders(): void
    {
        $html = '<!doctype html><html><body><p>Hello <strong>member</strong></p></body></html>';

        $sent = MailSettings::send('member@example.com', 'Confirm your email', $html);

        $this->assertTrue($sent);

        $message = $this->transport->messages()->first()->getOriginalMessage();

        // The part leaving the server is HTML - through raw() this reads "plain".
        $this->assertSame('text', $message->getBody()->getMediaType());
        $this->assertSame('html', $message->getBody()->getMediaSubtype());

        // ...and the document itself survives the trip.
        $this->assertStringContainsString('<strong>member</strong>', $message->getHtmlBody());
        $this->assertNull($message->getTextBody());
    }

    public function test_recipient_and_subject_are_carried(): void
    {
        MailSettings::send('member@example.com', 'Confirm your new OurMonie email address', '<p>Hi</p>');

        $message = $this->transport->messages()->first()->getOriginalMessage();

        $this->assertSame('member@example.com', $message->getTo()[0]->getAddress());
        $this->assertSame('Confirm your new OurMonie email address', $message->getSubject());
    }

    public function test_sending_is_skipped_when_email_is_switched_off(): void
    {
        Setting::where('key', 'mail.enabled')->update(['value' => '0']);

        $sent = MailSettings::send('member@example.com', 'Subject', '<p>Hi</p>');

        $this->assertFalse($sent);
        $this->assertCount(0, $this->transport->messages());
    }
}
