<?php
// Moved to the Catalog module at /categories.
require_once __DIR__ . '/../src/load.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') Ims\Kernel\Moved::action('/categories');
Ims\Kernel\Moved::to('/categories');
