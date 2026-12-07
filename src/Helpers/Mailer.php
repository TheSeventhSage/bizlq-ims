<?php
// Requires PHPMailer:  composer require phpmailer/phpmailer
// (already vendored under /vendor; autoloaded in bootstrap.php)

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * Mailer - transactional email over SMTP via PHPMailer. SMTP creds come from the
 * MAIL_* config constants (set them via environment variables in production).
 */
class Mailer
{
    /**
     * Send the account verification email. Returns true on success, false on failure
     * (failure is logged; the caller decides how to surface it).
     */
    public static function sendVerification(string $toEmail, string $toName, string $verifyUrl): bool
    {
        if (!class_exists(PHPMailer::class)) {
            Logger::error('Mailer: PHPMailer not installed (run: composer require phpmailer/phpmailer).');
            return false;
        }

        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

        $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;color:#0f172a">'
              . '<h2 style="color:#2563eb">Welcome to BIZLQ</h2>'
              . '<p>Hi ' . $safeName . ',</p>'
              . '<p>Please confirm your email address to activate your BIZLQ account.</p>'
              . '<p style="margin:28px 0"><a href="' . $safeUrl . '" '
              . 'style="background:#2563eb;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:bold">'
              . 'Verify My Email</a></p>'
              . '<p style="font-size:13px;color:#64748b">This link expires in 24 hours. '
              . 'If the button doesn\'t work, paste this URL into your browser:<br>' . $safeUrl . '</p>'
              . '<p style="font-size:12px;color:#94a3b8">If you didn\'t create a BIZLQ account, you can ignore this email.</p>'
              . '</div>';

        $text = "Welcome to BIZLQ\n\nHi {$toName},\n\n"
              . "Confirm your email to activate your account:\n{$verifyUrl}\n\n"
              . "This link expires in 24 hours.\n";

        return self::send($toEmail, $toName, 'Verify your BIZLQ account', $html, $text);
    }

    /**
     * Send a password-reset email (FR-RBAC-02). Returns true on success (failure is logged).
     */
    public static function sendPasswordReset(string $toEmail, string $toName, string $resetUrl): bool
    {
        if (!class_exists(PHPMailer::class)) {
            Logger::error('Mailer: PHPMailer not installed.');
            return false;
        }
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeUrl  = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

        $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;color:#0f172a">'
              . '<h2 style="color:#2563eb">Reset your password</h2>'
              . '<p>Hi ' . $safeName . ',</p>'
              . '<p>We received a request to reset your BIZLQ password. Click below to choose a new one.</p>'
              . '<p style="margin:28px 0"><a href="' . $safeUrl . '" '
              . 'style="background:#2563eb;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:bold">'
              . 'Reset My Password</a></p>'
              . '<p style="font-size:13px;color:#64748b">This link expires in 1 hour. '
              . 'If the button doesn\'t work, paste this URL into your browser:<br>' . $safeUrl . '</p>'
              . '<p style="font-size:12px;color:#94a3b8">If you didn\'t request this, you can safely ignore this email - your password stays the same.</p>'
              . '</div>';

        $text = "Reset your BIZLQ password\n\nHi {$toName},\n\n"
              . "Use this link to choose a new password (expires in 1 hour):\n{$resetUrl}\n\n"
              . "If you didn't request this, ignore this email.\n";

        return self::send($toEmail, $toName, 'Reset your BIZLQ password', $html, $text);
    }

    /**
     * Email an invoice/receipt to a customer (FR-CUST-05). $html is the already-rendered
     * invoice body. Returns true on success (failures are logged).
     */
    public static function sendInvoice(string $toEmail, string $toName, string $invoiceNumber,
                                       string $businessName, string $html): bool
    {
        if (!class_exists(PHPMailer::class)) {
            Logger::error('Mailer: PHPMailer not installed.');
            return false;
        }
        $subject = "Invoice {$invoiceNumber} from {$businessName}";
        $text = "Invoice {$invoiceNumber} from {$businessName}. Please view the attached invoice details.";
        return self::send($toEmail, $toName, $subject, $html, $text);
    }

    /**
     * Public send used by the async job worker (JobModel) for queued notifications/receipts.
     * Thin pass-through to the shared SMTP send. Returns true on success (failures are logged).
     */
    public static function sendRaw(string $toEmail, string $toName, string $subject, string $html, string $text): bool
    {
        if ($toEmail === '') { Logger::error('Mailer::sendRaw called with no recipient.'); return false; }
        return self::send($toEmail, $toName, $subject, $html, $text);
    }

    // Why the last send failed, for the mail test command.
    public static ?string $lastError = null;

    /** Shared SMTP send. Returns true on success (failures are logged). */
    private static function send(string $toEmail, string $toName, string $subject, string $html, string $text): bool
    {
        // Tests never send real email; they append to a log file.
        if (defined('IMS_TESTING')) {
            @file_put_contents(LOG_PATH . '/test-mail.log', date('c') . " to={$toEmail} subject={$subject}\n", FILE_APPEND);
            return true;
        }
        self::$lastError = null;
        try {
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = MAIL_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = MAIL_USERNAME;
            $mail->Password   = MAIL_PASSWORD;
            // Port 465 is implicit TLS ("SMTPS"); STARTTLS is for 587/25, which
            // negotiate encryption after connecting in plaintext. Mixing the two up
            // causes PHPMailer's generic "Could not connect to SMTP host" error.
            $mail->SMTPSecure = (MAIL_PORT === 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = MAIL_PORT;

            $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
            $mail->addAddress($toEmail, $toName);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->AltBody = $text;

            $mail->send();
            return true;
        } catch (PHPMailerException $e) {
            self::$lastError = $e->getMessage();
            Logger::error("Email '{$subject}' failed to {$toEmail}: " . $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            self::$lastError = $e->getMessage();
            Logger::error("Email '{$subject}' error to {$toEmail}: " . $e->getMessage());
            return false;
        }
    }
}
