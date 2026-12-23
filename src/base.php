<?php
declare(strict_types=1);

/* Socle commun : base de données, réglages, formatage, sécurité. */

/* Réglages du serveur, facultatifs : fichier .env à la racine (lignes BDC_NOM=valeur). */
foreach (is_file($env = dirname(__DIR__) . '/.env') ? file($env, FILE_IGNORE_NEW_LINES) : [] as $ligne) {
    if (preg_match('/^\s*(BDC_[A-Z]+)\s*=\s*"?([^"]*?)"?\s*$/', $ligne, $m) && getenv($m[1]) === false) {
        putenv("$m[1]=$m[2]");
    }
}

date_default_timezone_set(getenv('BDC_FUSEAU') ?: 'Africa/Brazzaville');

const DEVISES = [
    // code => [nom, drapeau, unité de cotation conseillée]
    'EUR' => ['Euro', 'eu', 1],
    'USD' => ['Dollar américain', 'us', 1],
    'GBP' => ['Livre sterling', 'gb', 1],
    'CHF' => ['Franc suisse', 'ch', 1],
    'CAD' => ['Dollar canadien', 'ca', 1],
    'CNY' => ['Yuan chinois', 'cn', 1],
    'AED' => ['Dirham des Émirats', 'ae', 1],
    'ZAR' => ['Rand sud-africain', 'za', 1],
    'MAD' => ['Dirham marocain', 'ma', 1],
    'NGN' => ['Naira nigérian', 'ng', 100],
    'CDF' => ['Franc congolais', 'cd', 100],
    'XOF' => ['Franc CFA (UEMOA)', 'sn', 100],
    'JPY' => ['Yen japonais', 'jp', 100],
    'INR' => ['Roupie indienne', 'in', 100],
    'BRL' => ['Real brésilien', 'br', 1],
    'TRY' => ['Livre turque', 'tr', 1],
    'SAR' => ['Riyal saoudien', 'sa', 1],
    'QAR' => ['Riyal qatarien', 'qa', 1],
    'KWD' => ['Dinar koweïtien', 'kw', 1],
    'EGP' => ['Livre égyptienne', 'eg', 1],
    'GHS' => ['Cedi ghanéen', 'gh', 1],
    'KES' => ['Shilling kényan', 'ke', 100],
    'RWF' => ['Franc rwandais', 'rw', 100],
    'TZS' => ['Shilling tanzanien', 'tz', 1000],
    'UGX' => ['Shilling ougandais', 'ug', 1000],
    'DZD' => ['Dinar algérien', 'dz', 100],
    'TND' => ['Dinar tunisien', 'tn', 1],
    'MRU' => ['Ouguiya mauritanien', 'mr', 1],
    'GNF' => ['Franc guinéen', 'gn', 1000],
    'AOA' => ['Kwanza angolais', 'ao', 100],
    'ZMW' => ['Kwacha zambien', 'zm', 1],
    'ETB' => ['Birr éthiopien', 'et', 1],
    'SEK' => ['Couronne suédoise', 'se', 1],
    'NOK' => ['Couronne norvégienne', 'no', 1],
    'DKK' => ['Couronne danoise', 'dk', 1],
    'AUD' => ['Dollar australien', 'au', 1],
    'RUB' => ['Rouble russe', 'ru', 1],
    'KRW' => ['Won sud-coréen', 'kr', 1000],
    'SGD' => ['Dollar de Singapour', 'sg', 1],
];

/** Cours FICTIFS, pour que l'écran ne soit pas vide au premier lancement. */
const EXEMPLES = [
    'EUR' => [650, 665], 'USD' => [555, 585], 'GBP' => [735, 775], 'CHF' => [685, 725],
    'CAD' => [395, 425], 'CNY' => [76, 84], 'AED' => [148, 162], 'ZAR' => [29, 35],
    'MAD' => [57, 64], 'NGN' => [34, 42],
];

function db(): PDO
{
    static $db = null;
    if ($db) {
        return $db;
    }
    $fichier = getenv('BDC_BASE') ?: dirname(__DIR__) . '/data/change.sqlite';
    $db = new PDO('sqlite:' . $fichier, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $existe = $db->query("SELECT 1 FROM sqlite_master WHERE name = 'reglages'")->fetchColumn();
    if (!$existe) {
        installer($db);
    } elseif (!$db->query("SELECT 1 FROM reglages WHERE cle = 'logo_seul'")->fetchColumn()) {
        // Base créée avec la première version : on ajoute la marque sans toucher aux cours ni aux textes personnalisés.
        $db->exec("BEGIN IMMEDIATE;
            UPDATE reglages SET valeur = 'Office Change' WHERE cle = 'societe' AND valeur = 'Votre bureau de change';
            INSERT OR IGNORE INTO reglages SELECT 'logo_seul', CASE valeur WHEN '' THEN '1' ELSE '0' END FROM reglages WHERE cle = 'logo';
            UPDATE reglages SET valeur = 'assets/logo.png' WHERE cle = 'logo' AND valeur = '';
            UPDATE reglages SET valeur = valeur + 1 WHERE cle = 'version';
            COMMIT");
    }
    return $db;
}

function installer(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
    $db->exec('CREATE TABLE IF NOT EXISTS reglages (cle TEXT PRIMARY KEY, valeur TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS devises (
        code TEXT PRIMARY KEY, unite INTEGER NOT NULL DEFAULT 1,
        achat REAL, vente REAL, position INTEGER NOT NULL DEFAULT 0, visible INTEGER NOT NULL DEFAULT 1)');
    $db->exec('CREATE TABLE IF NOT EXISTS historique (
        id INTEGER PRIMARY KEY, date TEXT NOT NULL, utilisateur TEXT NOT NULL, code TEXT NOT NULL, unite INTEGER NOT NULL,
        ancien_achat REAL, ancien_vente REAL, achat REAL, vente REAL)');
    $db->exec("CREATE TABLE IF NOT EXISTS utilisateurs (
        id INTEGER PRIMARY KEY, nom TEXT NOT NULL UNIQUE COLLATE NOCASE, passe TEXT NOT NULL,
        role TEXT NOT NULL CHECK (role IN ('gerant','agent')))");
    $db->exec('CREATE TABLE IF NOT EXISTS echecs (ip TEXT NOT NULL, date INTEGER NOT NULL)');
    $r = $db->prepare('INSERT OR IGNORE INTO reglages VALUES (?, ?)');
    foreach ([
        'societe' => 'Office Change',
        'agence' => 'Agence principale',
        'messages' => "Vérifiez votre argent avant de quitter le guichet.\nDemandez toujours votre reçu.",
        'lignes' => '8', 'secondes' => '12', 'logo' => 'assets/logo.png', 'logo_seul' => '1',
        'exemple' => '1', 'publie_le' => '', 'version' => '1',
    ] as $cle => $valeur) {
        $r->execute([$cle, $valeur]);
    }
    $d = $db->prepare('INSERT OR IGNORE INTO devises (code, unite, achat, vente, position) VALUES (?, ?, ?, ?, ?)');
    $i = 0;
    foreach (EXEMPLES as $code => [$achat, $vente]) {
        $d->execute([$code, DEVISES[$code][2], $achat, $vente, ++$i]);
    }
    $db->exec('COMMIT');
}

function requete(string $sql, array $p = []): PDOStatement
{
    $s = db()->prepare($sql);
    $s->execute($p);
    return $s;
}

function reglage(string $cle): string
{
    return (string) requete('SELECT valeur FROM reglages WHERE cle = ?', [$cle])->fetchColumn();
}

function regler(string $cle, string $valeur): void
{
    requete('INSERT INTO reglages VALUES (?, ?) ON CONFLICT(cle) DO UPDATE SET valeur = excluded.valeur', [$cle, $valeur]);
}

/** Demande aux écrans déjà allumés de se recharger (nom, logo, mise en page). */
function rafraichir_ecrans(): void
{
    regler('version', (string) ((int) reglage('version') + 1));
}

function devises(bool $visibles = false): array
{
    return requete('SELECT * FROM devises ' . ($visibles ? 'WHERE visible = 1 ' : '') . 'ORDER BY position, code')->fetchAll();
}

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** « 1 234,5 » => 1234.5 ; vide => null ; saisie invalide => false. */
function lire_nombre(string $s): float|null|false
{
    $s = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($s));
    if ($s === '') {
        return null;
    }
    if (!preg_match('/^\d{1,9}([.,]\d{1,3})?$/', $s)) {
        return false;
    }
    $n = (float) str_replace(',', '.', $s);
    return $n > 0 ? $n : false;
}

function decimales(float|int|string|null $n): int
{
    if ($n === null) {
        return 0;
    }
    $t = rtrim(number_format((float) $n, 3, '.', ''), '0');
    return strlen($t) - strpos($t, '.') - 1;
}

function nombre(float|int|string|null $n, ?int $dec = null): string
{
    return $n === null ? '–' : number_format((float) $n, $dec ?? decimales($n), ',', "\u{00A0}");
}

/** Données envoyées à l'écran. Même nombre de décimales partout, pour aligner les chiffres. */
function donnees_ecran(): array
{
    $liste = devises(true);
    $dec = 0;
    foreach ($liste as $d) {
        $dec = max($dec, decimales($d['achat']), decimales($d['vente']));
    }
    return [
        'version' => (int) reglage('version'),
        'exemple' => reglage('exemple') === '1',
        'publie_le' => reglage('publie_le'),
        'maintenant' => time(),
        'devises' => array_map(fn ($d) => [
            'code' => $d['code'],
            'nom' => DEVISES[$d['code']][0],
            'drapeau' => DEVISES[$d['code']][1],
            'unite' => nombre($d['unite']),
            'achat' => nombre($d['achat'], $dec),
            'vente' => nombre($d['vente'], $dec),
        ], $liste),
    ];
}

function entetes(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
}
