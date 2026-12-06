<?php

declare(strict_types=1);

namespace tests\Exhaust;

use Exhaust\Mailer\MailerWrapper;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPUnit\Framework\TestCase;

/**
 * MailerWrapper builds a PHPMailer message. Nothing here sends mail (no SMTP server in the tests).
 */
final class MailerTest extends TestCase
{
    public function test_constructor_creates_phpmailer_with_smtps_defaults(): void
    {
        $mailer = new MailerWrapper();

        $this->assertInstanceOf(PHPMailer::class, $mailer->mailerObject);
        $this->assertSame('smtp', $mailer->mailerObject->Mailer);
        $this->assertTrue($mailer->mailerObject->SMTPAuth);
        $this->assertSame(PHPMailer::ENCRYPTION_SMTPS, $mailer->mailerObject->SMTPSecure);
        $this->assertSame(465, $mailer->mailerObject->Port);
    }

    public function test_constructor_config_starttls_and_no_auth(): void
    {
        $mailer = new MailerWrapper(['SMTPSecure' => true, 'SMTPAuth' => false, 'isSMTP' => false]);

        $this->assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mailer->mailerObject->SMTPSecure);
        $this->assertSame(587, $mailer->mailerObject->Port);
        $this->assertFalse($mailer->mailerObject->SMTPAuth);
        $this->assertSame('mail', $mailer->mailerObject->Mailer);
    }

    public function test_server_credentials_and_debug(): void
    {
        $mailer = (new MailerWrapper())
            ->setSMTPServer('smtp.example.com')
            ->setCredentials('user@example.com', 'secret')
            ->activateDebug();

        $this->assertSame('smtp.example.com', $mailer->mailerObject->Host);
        $this->assertSame('user@example.com', $mailer->mailerObject->Username);
        $this->assertSame('secret', $mailer->mailerObject->Password);
        $this->assertSame(SMTP::DEBUG_SERVER, $mailer->mailerObject->SMTPDebug);
    }

    public function test_deprecated_setSenderCredetials_still_sets_credentials(): void
    {
        $mailer = (new MailerWrapper())->setSenderCredetials('user@example.com', 'secret');

        $this->assertSame('user@example.com', $mailer->mailerObject->Username);
        $this->assertSame('secret', $mailer->mailerObject->Password);
    }

    public function test_addresses_go_to_phpmailer_as_address_then_name(): void
    {
        $mailer = (new MailerWrapper())
            ->setFrom('System', 'noreply@example.com')
            ->addRecipient('Alice', 'alice@example.com')
            ->addReplyTo('Support', 'support@example.com')
            ->addCC('cc@example.com')
            ->addBCC('bcc@example.com');

        $this->assertSame('noreply@example.com', $mailer->mailerObject->From);
        $this->assertSame('System', $mailer->mailerObject->FromName);
        $this->assertSame([['alice@example.com', 'Alice']], $mailer->mailerObject->getToAddresses());
        $this->assertSame([['Alice', 'alice@example.com']], $mailer->destinations);
        // phpmailer 6.x devuelve un mapa por direccion; 7.x una lista de pares [direccion, nombre].
        $replyTo = $mailer->mailerObject->getReplyToAddresses();
        $this->assertContains('support@example.com', array_map(
            static fn ($key, $value): string => is_array($value) ? (string) $value[0] : (string) $key,
            array_keys($replyTo),
            $replyTo,
        ));
        $this->assertSame([['cc@example.com', '']], $mailer->mailerObject->getCcAddresses());
        $this->assertSame([['bcc@example.com', '']], $mailer->mailerObject->getBccAddresses());
        $this->assertTrue($mailer->isSentToCopy);
        $this->assertTrue($mailer->isSentToHiddenCopy);
    }

    public function test_subject_body_and_alt_body(): void
    {
        $mailer = (new MailerWrapper())
            ->isHTML(true)
            ->setSubject('Welcome')
            ->setBody('<p>Hello</p>')
            ->setAltBody('Hello');

        $this->assertSame('Welcome', $mailer->mailerObject->Subject);
        $this->assertSame('<p>Hello</p>', $mailer->mailerObject->Body);
        $this->assertSame('Hello', $mailer->mailerObject->AltBody);
        $this->assertSame(PHPMailer::CONTENT_TYPE_TEXT_HTML, $mailer->mailerObject->ContentType);
    }

    public function test_attachment_is_added(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'exhaust_mail_');
        file_put_contents($file, 'report');
        try {
            $mailer = (new MailerWrapper())->addAttachment($file, 'report.txt');

            $this->assertTrue($mailer->mailerObject->attachmentExists());
            $this->assertSame([['filePath' => $file, 'fileName' => 'report.txt']], $mailer->attachments);
        } finally {
            unlink($file);
        }
    }

    public function test_echoToCli_never_prints_the_credentials(): void
    {
        $mailer = (new MailerWrapper())
            ->setSMTPServer('smtp.example.com')
            ->setCredentials('user@example.com', 'top-secret')
            ->addRecipient('Alice', 'alice@example.com')
            ->setSubject('Hi');

        ob_start();
        $mailer->echoToCli('extra');
        $out = (string) ob_get_clean();

        $this->assertStringNotContainsString('top-secret', $out);
        $this->assertStringNotContainsString('user@example.com', $out);
        $this->assertStringContainsString('smtp.example.com', $out);
        $this->assertStringContainsString('alice@example.com', $out);
        $this->assertStringContainsString('extra', $out);
    }

    public function test_sentStatus_is_null_before_send(): void
    {
        $this->assertNull((new MailerWrapper())->getSentStatus());
    }
}
