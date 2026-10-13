<?php
// 040: report units that are not whole factors (F-060); changes nothing.
$bad = $pdo->query('SELECT tenant_id, id, name, factor FROM product_uoms WHERE factor < 2 OR factor <> FLOOR(factor)')->fetchAll(PDO::FETCH_ASSOC);
foreach ($bad as $u) echo "  040: business {$u['tenant_id']} unit #{$u['id']} '{$u['name']}' has factor {$u['factor']}; the owner must fix it\n";
echo '  040: ' . count($bad) . " unit(s) need the owner\n";
