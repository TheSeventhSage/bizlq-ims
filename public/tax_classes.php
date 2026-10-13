<?php
// Moved to the Tax module at /tax-classes.
require_once __DIR__ . '/../src/load.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') Ims\Kernel\Moved::action('/tax-classes', ['assign_category' => '/tax-classes/categories']);
Ims\Kernel\Moved::to('/tax-classes');
