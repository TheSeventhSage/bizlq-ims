<?php
// Stops a web request with a clear page when migrations are pending.
final class SchemaGuard
{
    public static function check(): void
    {
        try {
            $files = count(glob(__DIR__ . '/../../database/migrations/*.sql')) + count(glob(__DIR__ . '/../../database/migrations/*.php'));
            $applied = (int)Database::fetchValue('SELECT COUNT(*) FROM schema_migrations');
        } catch (Throwable) {
            return;   // no tracker yet: the migrate tool will create it
        }
        if ($applied >= $files) return;
        if (!headers_sent()) { http_response_code(503); header('Retry-After: 300'); header('Content-Type: text/html; charset=utf-8'); }
        Logger::error('Database is behind the code: ' . ($files - $applied) . ' migration(s) pending.');
        echo '<!doctype html><meta charset="utf-8"><title>Database update needed</title><body style="font-family:sans-serif;max-width:34rem;margin:4rem auto;padding:0 1rem">'
           . '<h1>The database needs updating</h1><p>The program has been updated, but the database has not been brought up to date yet. '
           . 'Nothing is lost. Ask whoever looks after this system to run <code>php database/migrate.php</code>, then reload this page.</p></body>';
        exit;
    }
}
