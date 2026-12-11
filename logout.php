<?php

declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';
logout_session();
header('Location: index.php');
exit;
