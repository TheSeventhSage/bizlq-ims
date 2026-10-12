<?php
// Front controller for routed pages; old pages are still served directly.
require_once __DIR__ . '/../src/load.php';
(new Bizlq\Core\Kernel\Kernel(new Ims\Kernel\ImsApp()))->run();
