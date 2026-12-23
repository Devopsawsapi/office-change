<?php
/* Température et marchés affichés sur l'écran. Le serveur garde les réponses : les écrans n'appellent jamais ces services. */
declare(strict_types=1);

const VILLES = [
    'Brazzaville' => [-4.27, 15.28], 'Pointe-Noire' => [-4.78, 11.86], 'Dolisie' => [-4.2, 12.67], 'Nkayi' => [-4.18, 13.29],
    'Oyo' => [-1.16, 15.97], 'Owando' => [-0.48, 15.9], 'Ouesso' => [1.61, 16.05], 'Impfondo' => [1.62, 18.06],
    'Kinshasa' => [-4.33, 15.31], 'Libreville' => [0.39, 9.45], 'Port-Gentil' => [-0.72, 8.78], 'Douala' => [4.05, 9.7],
    'Yaoundé' => [3.87, 11.52], 'Bangui' => [4.36, 18.56], 'N’Djamena' => [12.11, 15.04], 'Malabo' => [3.75, 8.78], 'Bata' => [1.86, 9.77],
];

/** Paires affichées : [nom, monnaie du haut, monnaie du bas, décimales]. Calculées à partir des taux de la BCE pour 1 euro. */
const PAIRES = [
    ['EUR/USD', 'EUR', 'USD', 4], ['GBP/USD', 'GBP', 'USD', 4], ['USD/CHF', 'USD', 'CHF', 4], ['USD/CNY', 'USD', 'CNY', 4], ['USD/JPY', 'USD', 'JPY', 2],
    ['USD/ZAR', 'USD', 'ZAR', 2], ['USD/CAD', 'USD', 'CAD', 4], ['USD/TRY', 'USD', 'TRY', 2], ['USD/INR', 'USD', 'INR', 2], ['EUR/GBP', 'EUR', 'GBP', 4],
];

const VIE_COURS = 7 * 86400; // au-delà, un cours de bourse n'est plus montré au client

/** Renvoie [statut, en-têtes en minuscules, corps]. */
function telecharger(string $url, array $entetes): array
{
    if (str_starts_with($url, 'https') && !extension_loaded('openssl')) {
        throw new RuntimeException('l’extension openssl de PHP est désactivée');
    }
    $f = @fopen($url, 'r', false, stream_context_create(['http' => [
        'header' => implode("\r\n", $entetes), 'timeout' => 6, 'ignore_errors' => true, 'follow_location' => 0,
    ]]));
    if (!$f) {
        throw new RuntimeException('service injoignable');
    }
    $statut = 0;
    $h = [];
    foreach (stream_get_meta_data($f)['wrapper_data'] ?? [] as $ligne) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $ligne, $m)) {
            $statut = (int) $m[1];
        } elseif (str_contains($ligne, ':')) {
            [$k, $v] = explode(':', $ligne, 2);
            $h[strtolower($k)] = trim($v);
        }
    }
    $corps = (string) stream_get_contents($f, 3000000);
    fclose($f);
    return [$statut, $h, $corps];
}

/** Réponse gardée en base, renouvelée seulement quand elle est périmée. En cas de panne, l'ancienne reste. */
function en_reserve(string $cle, string $url, array $entetes, int $duree, callable $lire): array
{
    $r = json_decode(reglage($cle), true) ?: [];
    if (($r['url'] ?? '') !== $url) {
        $r = ['url' => $url];
    }
    if (time() < ($r['prochain'] ?? 0)) {
        return $r;
    }
    // Noté avant l'appel : les autres écrans n'interrogent pas le service en même temps, et une panne attend 10 minutes.
    $r['prochain'] = time() + 600;
    regler($cle, json_encode($r));
    try {
        if (!empty($r['modifie'])) {
            $entetes[] = 'If-Modified-Since: ' . $r['modifie'];
        }
        [$statut, $h, $corps] = telecharger($url, $entetes);
        if ($statut === 200 || $statut === 203) {
            $r['donnees'] = $lire($corps);
            $r['modifie'] = $h['last-modified'] ?? '';
        } elseif ($statut !== 304) {
            throw new RuntimeException("réponse $statut du service");
        }
        $r['prochain'] = max(time() + $duree, (int) strtotime($h['expires'] ?? '')) + random_int(10, 180);
        $r['recu'] = time();
        $r['erreur'] = '';
    } catch (Throwable $e) {
        $r['erreur'] = $e->getMessage();
    }
    regler($cle, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    return $r;
}

function ville_meteo(): string
{
    return isset(VILLES[reglage('meteo_ville')]) ? reglage('meteo_ville') : 'Brazzaville';
}

function reserve_meteo(): array
{
    [$lat, $lon] = VILLES[ville_meteo()];
    $base = getenv('BDC_METEO') ?: 'https://api.met.no/weatherapi/locationforecast/2.0/compact';
    return en_reserve('cache_meteo', "$base?lat=$lat&lon=$lon", ['User-Agent: OfficeChange/1.0 ' . reglage('meteo_contact')], 1800, function (string $json): array {
        $heures = [];
        foreach (array_slice(json_decode($json, true, 64, JSON_THROW_ON_ERROR)['properties']['timeseries'] ?? [], 0, 30) as $p) {
            $suite = $p['data']['next_1_hours'] ?? $p['data']['next_6_hours'] ?? [];
            $heures[] = [strtotime($p['time']), (float) $p['data']['instant']['details']['air_temperature'], $suite['summary']['symbol_code'] ?? ''];
        }
        return $heures ?: throw new RuntimeException('réponse météo illisible');
    });
}

/** Température de l'heure en cours, ou null. */
function meteo(): ?array
{
    if (reglage('meteo_on') !== '1') {
        return null;
    }
    $actuelle = null;
    foreach (reserve_meteo()['donnees'] ?? [] as $h) {
        if ($h[0] <= time() + 1800) {
            $actuelle = $h;
        }
    }
    if (!$actuelle || $actuelle[0] < time() - 7200) {
        return null;
    }
    $c = $actuelle[2];
    [$image, $texte] = match (true) {
        str_contains($c, 'thunder') => ['orage', 'orage'],
        str_contains($c, 'rain'), str_contains($c, 'sleet'), str_contains($c, 'snow') => ['pluie', 'pluie'],
        str_starts_with($c, 'fog') => ['nuage', 'brouillard'],
        str_starts_with($c, 'cloudy') => ['nuage', 'nuageux'],
        str_starts_with($c, 'partlycloudy') => [str_ends_with($c, 'night') ? 'eclaircie-nuit' : 'eclaircie', 'éclaircies'],
        str_starts_with($c, 'fair'), str_starts_with($c, 'clearsky') => [str_ends_with($c, 'night') ? 'nuit' : 'soleil', 'ciel dégagé'],
        default => ['', ''],
    };
    return ['ville' => ville_meteo(), 'temperature' => str_replace('-', '−', (string) (int) round($actuelle[1])), 'image' => $image, 'texte' => $texte];
}

function reserve_marches(): array
{
    return en_reserve('cache_marches', getenv('BDC_BCE') ?: 'https://www.ecb.europa.eu/stats/eurofxref/eurofxref-hist-90d.xml', ['User-Agent: OfficeChange/1.0'], 7200, function (string $xml): array {
        $jours = [];
        foreach (preg_split('/<Cube\s+time=/', $xml) as $i => $bloc) {
            if ($i === 0 || !preg_match('/^["\'](\d{4}-\d\d-\d\d)/', $bloc, $d)) {
                continue;
            }
            preg_match_all('/currency=["\']([A-Z]{3})["\']\s+rate=["\']([\d.]+)["\']/', $bloc, $t);
            $jours[$d[1]] = array_map('floatval', array_combine($t[1], $t[2])) + ['EUR' => 1.0];
        }
        krsort($jours);
        return count($jours) >= 2 ? array_slice($jours, 0, 2) : throw new RuntimeException('réponse de la BCE illisible');
    });
}

function variation(float $v): array
{
    $v = round($v, 2);
    return ['sens' => $v <=> 0.0, 'variation' => nombre(abs($v), 2) . "\u{00A0}%"];
}

function date_courte(string $jour): string
{
    $mois = ['janv.', 'févr.', 'mars', 'avril', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    [, $m, $j] = explode('-', $jour);
    return (int) $j . ' ' . $mois[(int) $m - 1];
}

function trop_vieux(string $jour): bool
{
    return strtotime($jour) < time() - VIE_COURS;
}

/** Bourse saisie par le gérant : « Nom ; cours ; variation », une valeur par ligne. Renvoie null si une ligne est fausse. */
function lire_bourse(string $texte): ?array
{
    $liste = [];
    foreach (array_filter(array_map('trim', explode("\n", $texte))) as $ligne) {
        $c = array_map('trim', explode(';', $ligne));
        $cours = lire_nombre($c[1] ?? '');
        $var = str_replace(['%', ' ', "\u{00A0}", '−', ','], ['', '', '', '-', '.'], $c[2] ?? '');
        if ($c[0] === '' || mb_strlen($c[0]) > 24 || !$cours || count($c) > 3 || ($var !== '' && !preg_match('/^[+-]?\d{1,2}(\.\d{1,2})?$/', $var))) {
            return null;
        }
        $liste[] = ['nom' => $c[0], 'valeur' => nombre($cours)] + ($var === '' ? ['sens' => 0, 'variation' => ''] : variation((float) $var));
    }
    return $liste;
}

/** Groupes du bandeau, du plus général au plus local. */
function marches(): array
{
    $groupes = [];
    if (reglage('marches_off') !== '1') {
        $jours = reserve_marches()['donnees'] ?? [];
        $dates = array_keys($jours);
        if (count($dates) === 2 && !trop_vieux($dates[0])) {
            [$a, $b] = array_values($jours);
            $liste = [];
            foreach (PAIRES as [$nom, $haut, $bas, $dec]) {
                if (isset($a[$haut], $a[$bas], $b[$haut], $b[$bas])) {
                    $v = $a[$bas] / $a[$haut];
                    $liste[] = ['nom' => $nom, 'valeur' => nombre($v, $dec)] + variation(($v / ($b[$bas] / $b[$haut]) - 1) * 100);
                }
            }
            $groupes[] = ['titre' => 'Marché des devises', 'source' => 'BCE, ' . date_courte($dates[0]), 'liste' => $liste];
        }
    }
    $bourse = lire_bourse(reglage('bourse'));
    if ($bourse && !trop_vieux(reglage('bourse_date'))) {
        $groupes[] = ['titre' => 'Bourse', 'source' => date_courte(reglage('bourse_date')), 'liste' => $bourse];
    }
    return $groupes;
}

/** Une phrase pour l'administration : est-ce que ça marche, et sinon pourquoi ? */
function etat_reserve(array $r): string
{
    if (!empty($r['erreur'])) {
        return 'Problème : ' . $r['erreur'] . '. Nouvel essai automatique dans 10 minutes.';
    }
    return isset($r['recu']) ? 'Reçu le ' . date('d/m à H:i', $r['recu']) . '.' : 'Pas encore reçu.';
}
