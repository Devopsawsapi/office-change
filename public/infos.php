<?php
/* Température et marchés au format JSON, lus par l'écran toutes les 5 minutes. */
require dirname(__DIR__) . '/src/base.php';
require dirname(__DIR__) . '/src/infos.php';
entetes();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['meteo' => meteo(), 'marches' => marches()], JSON_UNESCAPED_UNICODE);
