<?php
/* Cours au format JSON, lus par l'écran toutes les 10 secondes. */
require dirname(__DIR__) . '/src/base.php';
entetes();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(donnees_ecran(), JSON_UNESCAPED_UNICODE);
