<?php
// Moved to the Locations module at /locations.
require_once __DIR__ . '/../src/load.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') Ims\Kernel\Moved::action('/locations');
Ims\Kernel\Moved::to('/locations');
