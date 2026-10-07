<?php
/**
 * 030a - fill customers.phone_e164 from the free-text customers.phone, with the shared normaliser
 * (Phone::normalize, the same function the CRM uses). A phone that is not a valid Nigerian mobile number
 * stays NULL: that customer is simply not synced. Idempotent and safe to re-run; only rows whose value
 * would change are written. Runs under database/migrate.php with $pdo in scope.
 */
$rows = $pdo->query("SELECT id, phone, phone_e164 FROM customers WHERE phone IS NOT NULL AND phone <> ''")->fetchAll(PDO::FETCH_ASSOC);
$set = $pdo->prepare('UPDATE customers SET phone_e164 = ? WHERE id = ?');
$changed = 0;
foreach ($rows as $r) {
    $norm = Phone::normalize((string)$r['phone']);
    if ($norm !== ($r['phone_e164'] ?? null)) { $set->execute([$norm, $r['id']]); $changed++; }
}
fwrite(STDOUT, "({$changed} customer phone(s) normalised) ");
