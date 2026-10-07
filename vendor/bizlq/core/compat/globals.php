<?php
/**
 * Optional: register the short global class names (Money, Phone, Csrf/CSRF, Flash, Sanitize, Logger,
 * Database, Http, HttpClient, Time, Uuid, Integration) for an app written against them, like the CRM.
 * An app that already has a global class of the same name (the IMS has its own Flash, Sanitize, Logger,
 * Database and CSRF) keeps it: a name already taken is skipped, never overwritten.
 *
 *     require __DIR__ . '/vendor/bizlq/core/autoload.php';
 *     require __DIR__ . '/vendor/bizlq/core/compat/globals.php';
 */
foreach (['Money', 'Phone', 'Integration', 'Csrf', 'CSRF' => 'Csrf', 'Flash', 'Sanitize', 'Logger', 'Database', 'Http', 'HttpClient', 'Time', 'Uuid'] as $alias => $class) {
    if (is_int($alias)) $alias = $class;
    if (!class_exists($alias, false)) class_alias('Bizlq\\Core\\' . $class, $alias);
}
