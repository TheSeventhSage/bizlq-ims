<?php
// Sends one test email through the app's own mailer.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

$to = trim((string)($argv[1] ?? ''));
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Usage: php database/mail_test.php you@example.com\n"); exit(2); }

echo "Server:  " . MAIL_HOST . ':' . MAIL_PORT . (MAIL_PORT === 465 ? ' (SSL)' : ' (STARTTLS)') . "\n";
echo "Login:   " . MAIL_USERNAME . "\n";
echo "From:    " . MAIL_FROM_NAME . ' <' . MAIL_FROM . ">\n";
echo "To:      {$to}\n";
echo "Sending...\n";

$at = date('j M Y, H:i:s');
$html = '<p>This is a test email from ' . htmlspecialchars(APP_NAME) . '.</p><p>If you can read it, sign-up and password reset emails will arrive too.</p><p>Sent ' . $at . ' from ' . htmlspecialchars(BASE_URL) . '.</p>';
$text = "This is a test email from " . APP_NAME . ".\nIf you can read it, sign-up and password reset emails will arrive too.\nSent {$at} from " . BASE_URL . ".";

if (Mailer::sendRaw($to, '', APP_NAME . ' mail test ' . $at, $html, $text)) {
    echo "Sent. Check the inbox, and the spam folder, for \"" . APP_NAME . " mail test\".\n";
    exit(0);
}
$why = (string)Mailer::$lastError;
echo "Failed: {$why}\n";
$hint = match (true) {
    str_contains($why, 'authenticate') => 'The login was refused. Check MAIL_USERNAME and MAIL_PASSWORD; Gmail needs an App Password.',
    str_contains($why, 'connect') => 'The server could not be reached. Check MAIL_HOST and MAIL_PORT (465 or 587); some hosts block outgoing SMTP.',
    str_contains($why, 'sender') || str_contains($why, 'From') => 'The sender was refused. MAIL_FROM usually must match the mailbox you log in with.',
    default => 'Check the MAIL_ settings in config/config.php.',
};
echo "Hint:   {$hint}\n";
exit(1);
