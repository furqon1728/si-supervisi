<?php
require_once __DIR__ . '/../../includes/auth.php';
app_require_roles(['teacher']);

$setupQuery = isset($_GET['setup']) ? '?setup=1' : '';
header('Location: ../profile.php' . $setupQuery);
exit;
