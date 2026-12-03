<?php
// Gedeelde onderdelen voor de agenda van boshuispleuntje.nl.
// Dit bestand is niet los op te vragen (zie .htaccess en de regel hieronder).
defined('PLEUNTJE') or exit;

date_default_timezone_set('Europe/Amsterdam');

const AIRBNB_VERVERS_SECONDEN = 15 * 60;
const MAX_MISLUKTE_POGINGEN = 8;
const BLOKKEER_SECONDEN = 15 * 60;

function instellingen(): array
{
    static $instellingen = null;
    if ($instellingen === null) {
        $instellingen = require __DIR__ . '/instellingen.php';
    }
    return $instellingen;
}

// De gegevens staan bij voorkeur buiten de map van de website, zodat ze nooit
// via een webadres op te vragen zijn. Lukt dat niet, dan in een afgeschermde map.
function gegevensmap(): string
{
    static $map = null;
    if ($map !== null) return $map;

    $kandidaten = [
        dirname(__DIR__, 3) . '/pleuntje-gegevens',
        __DIR__ . '/gegevens',
    ];
    foreach ($kandidaten as $kandidaat) {
        if (!is_dir($kandidaat)) @mkdir($kandidaat, 0700, true);
        if (is_dir($kandidaat) && is_writable($kandidaat)) {
            $map = $kandidaat;
            return $map;
        }
    }
    throw new RuntimeException('Geen schrijfbare map voor gegevens gevonden.');
}

function lees_json(string $naam, $standaard)
{
    $pad = gegevensmap() . '/' . $naam;
    if (!is_file($pad)) return $standaard;
    $inhoud = @file_get_contents($pad);
    if ($inhoud === false) return $standaard;
    $data = json_decode($inhoud, true);
    return $data === null ? $standaard : $data;
}

function schrijf_json(string $naam, $data): void
{
    $pad = gegevensmap() . '/' . $naam;
    $tijdelijk = $pad . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (@file_put_contents($tijdelijk, $json, LOCK_EX) === false || !@rename($tijdelijk, $pad)) {
        @unlink($tijdelijk);
        throw new RuntimeException('Opslaan mislukt.');
    }
    // Bewaar ook een reservekopie per dag, voor het geval er iets misgaat.
    if ($naam === 'blokkades.json') {
        @copy($pad, gegevensmap() . '/reserve-blokkades-' . date('Y-m-d') . '.json');
    }
}

// Een slot zodat twee wijzigingen tegelijk elkaar niet overschrijven.
function met_slot(callable $taak)
{
    $slot = fopen(gegevensmap() . '/.slot', 'c');
    flock($slot, LOCK_EX);
    try {
        return $taak();
    } finally {
        flock($slot, LOCK_UN);
        fclose($slot);
    }
}

function geldige_datum($datum): bool
{
    if (!is_string($datum) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum)) return false;
    [$j, $m, $d] = array_map('intval', explode('-', $datum));
    return checkdate($m, $d, $j);
}

function volgende_dag(string $datum, int $aantal = 1): string
{
    return (new DateTimeImmutable($datum))->modify(($aantal >= 0 ? '+' : '') . $aantal . ' day')->format('Y-m-d');
}

// Alle nachten van aankomst tot (niet met) vertrek.
function nachten(string $aankomst, string $vertrek): array
{
    $uit = [];
    for ($dag = $aankomst; $dag < $vertrek; $dag = volgende_dag($dag)) {
        $uit[] = $dag;
        if (count($uit) > 800) break; // veiligheidsgrens
    }
    return $uit;
}

// ---------- Inloggen op /beheer ----------

const COOKIE_NAAM = 'pleuntje_beheer';
const INLOG_DAGEN = 90;

function opgeslagen(): array
{
    return lees_json('instellingen.json', []);
}

function opzet_nodig(): bool
{
    $o = opgeslagen();
    return empty($o['wachtwoord_hash']) || ($o['opzet_id'] ?? '') !== instellingen()['opzet_id'];
}

function ingelogd(): bool
{
    $token = $_COOKIE[COOKIE_NAAM] ?? '';
    if (!is_string($token) || strlen($token) !== 64 || opzet_nodig()) return false;
    $sessies = lees_json('sessies.json', []);
    $verloopt = $sessies[hash('sha256', $token)] ?? 0;
    return $verloopt > time();
}

// ---------- Blokkades van Marjolein ----------

function blokkades(): array
{
    $data = lees_json('blokkades.json', null);
    if ($data === null) {
        // Eerste keer: neem de boekingen over die al op de site stonden.
        $data = require __DIR__ . '/startdata.php';
        schrijf_json('blokkades.json', $data);
    }
    return $data;
}

// ---------- Boekingsregels (in te stellen op /beheer) ----------

const STANDAARD_REGELS = [
    'minNachten' => 2,       // minimaal aantal nachten
    'maxNachten' => 21,      // maximaal aantal nachten (3 weken)
    'dagenVooraf' => 2,      // zoveel dagen van tevoren minimaal boeken
    'maandenVooruit' => 12,  // zo ver vooruit kan men boeken
];

const REGEL_GRENZEN = [
    'minNachten' => [1, 30],
    'maxNachten' => [1, 120],
    'dagenVooraf' => [0, 60],
    'maandenVooruit' => [1, 23],
];

function regels(): array
{
    $opgeslagen = lees_json('instellingen.json', [])['regels'] ?? [];
    $regels = STANDAARD_REGELS;
    foreach ($regels as $sleutel => $standaard) {
        if (isset($opgeslagen[$sleutel]) && is_int($opgeslagen[$sleutel])) $regels[$sleutel] = $opgeslagen[$sleutel];
    }
    return $regels;
}

// Geeft een foutmelding terug als een periode niet aan de regels voldoet, anders null.
function controleer_regels(string $aankomst, string $vertrek): ?string
{
    $r = regels();
    $vandaag = date('Y-m-d');
    $n = count(nachten($aankomst, $vertrek));
    if ($aankomst < volgende_dag($vandaag, $r['dagenVooraf'])) {
        return $r['dagenVooraf'] === 0
            ? 'Die aankomstdag is al voorbij.'
            : "Boeken kan minstens {$r['dagenVooraf']} dagen van tevoren.";
    }
    $laatste = (new DateTimeImmutable($vandaag))->modify("+{$r['maandenVooruit']} months")->format('Y-m-d');
    if ($aankomst > $laatste) return "Boeken kan tot {$r['maandenVooruit']} maanden vooruit.";
    if ($n < $r['minNachten']) return "Je boekt minimaal {$r['minNachten']} nachten.";
    if ($n > $r['maxNachten']) return "Je boekt maximaal {$r['maxNachten']} nachten.";
    return null;
}

// ---------- Eigen notities bij Airbnb-boekingen (alleen zichtbaar op /beheer) ----------

// Vaste sleutel per Airbnb-boeking: de reserveringscode (blijft gelijk als de datums wijzigen), anders de datums
function airbnb_sleutel(array $b): string
{
    if (!empty($b['link']) && preg_match('~/details/([A-Za-z0-9]+)$~', $b['link'], $m)) return $m[1];
    return $b['aankomst'] . '_' . $b['vertrek'];
}

function airbnb_notities(): array
{
    $lijst = lees_json('airbnb-notities.json', []);
    // Privacy: notities 30 dagen na vertrek vanzelf opruimen
    $grens = volgende_dag(date('Y-m-d'), -30);
    $bewaren = array_filter($lijst, fn($n) => ($n['vertrek'] ?? '') >= $grens);
    if (count($bewaren) !== count($lijst)) schrijf_json('airbnb-notities.json', $bewaren);
    return $bewaren;
}

// ---------- Privé-agenda voor Marjoleins eigen Google Agenda ----------

// Geheime sleutel in de link van de privé-agenda. Wordt de eerste keer vanzelf gemaakt.
function prive_agenda_sleutel(bool $nieuw = false): string
{
    // Bestaat de sleutel al, dan alleen lezen (geen slot nodig)
    if (!$nieuw) {
        $bestaand = lees_json('instellingen.json', [])['prive_agenda_sleutel'] ?? '';
        if (is_string($bestaand) && strlen($bestaand) === 32) return $bestaand;
    }
    return met_slot(function () use ($nieuw) {
        $o = lees_json('instellingen.json', []);
        if ($nieuw || empty($o['prive_agenda_sleutel'])) {
            $o['prive_agenda_sleutel'] = bin2hex(random_bytes(16));
            schrijf_json('instellingen.json', $o);
        }
        return $o['prive_agenda_sleutel'];
    });
}

// ---------- Aanvragen via het formulier op boshuispleuntje.nl ----------

function aanvragen(): array
{
    $lijst = lees_json('aanvragen.json', []);
    // Privacy: open aanvragen waarvan de vertrekdatum ruim voorbij is, worden vanzelf opgeruimd.
    $grens = volgende_dag(date('Y-m-d'), -30);
    $bewaren = array_values(array_filter($lijst, fn($a) => $a['vertrek'] >= $grens));
    if (count($bewaren) !== count($lijst)) schrijf_json('aanvragen.json', $bewaren);
    return $bewaren;
}

// ---------- E-mail ----------

const MAIL_AFZENDER = 'info@boshuispleuntje.nl';
const MAIL_AFZENDER_NAAM = 'Boshuis Pleuntje';
const MAIL_MARJOLEIN = 'info@boshuispleuntje.nl';
const MAIL_RESERVEKOPIE = 'mbothoff@gmail.com'; // wekelijkse reservekopie naar haar Gmail (28 okt 2026, wens Marjolein: niet tussen de boekingen)

// Verstuurt een e-mail via de mailserver van Vimexx. Antwoorden gaan naar info@ (mailbox bij Vimexx, staat in haar Gmail-app).
// Met $html erbij gaat er een mail met opmaak (bijv. een plaatje) én de gewone tekst als reserve.
// $html: dezelfde mail met opmaak (klikbare links); de gewone tekst gaat altijd mee als reserve.
// $plaatjes = ['naam' => pad naar jpg]: als bijlage onderaan de mail.
function stuur_mail(string $aan, string $onderwerp, string $tekst, ?string $antwoordAan = null, ?string $html = null, array $plaatjes = []): bool
{
    if (!filter_var($aan, FILTER_VALIDATE_EMAIL)) return false;
    // Antwoordadres: standaard info@; bij een formulier van een gast diens eigen adres
    $antwoord = ($antwoordAan && filter_var($antwoordAan, FILTER_VALIDATE_EMAIL)) ? $antwoordAan : MAIL_MARJOLEIN;
    $koppen = [
        'From: ' . mb_encode_mimeheader(MAIL_AFZENDER_NAAM, 'UTF-8') . ' <' . MAIL_AFZENDER . '>',
        'Reply-To: ' . $antwoord,
        'MIME-Version: 1.0',
    ];
    $tekst = str_replace(["\r\n", "\r"], "\n", $tekst);
    $bijlagen = [];
    foreach ($plaatjes as $naam => $pad) {
        $inhoud = is_readable($pad) ? file_get_contents($pad) : false;
        if ($inhoud !== false) $bijlagen[$naam] = $inhoud;
    }
    if ($html === null && !$bijlagen) {
        $koppen[] = 'Content-Type: text/plain; charset=UTF-8';
        $koppen[] = 'Content-Transfer-Encoding: 8bit';
        $body = $tekst;
    } else {
        // Inhoud: alleen tekst, of tekst + opmaak
        if ($html === null) {
            $inhoudKop = "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";
            $inhoudBody = chunk_split(base64_encode($tekst));
        } else {
            $alt = 'pleuntje-a-' . bin2hex(random_bytes(8));
            $inhoudKop = 'Content-Type: multipart/alternative; boundary="' . $alt . '"';
            $inhoudBody = "--$alt\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($tekst))
                . "--$alt\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($html))
                . "--$alt--\r\n";
        }
        if (!$bijlagen) {
            foreach (explode("\r\n", $inhoudKop) as $regel) $koppen[] = $regel;
            $body = $inhoudBody;
        } else {
            $mix = 'pleuntje-m-' . bin2hex(random_bytes(8));
            $koppen[] = 'Content-Type: multipart/mixed; boundary="' . $mix . '"';
            $body = "--$mix\r\n" . $inhoudKop . "\r\n\r\n" . $inhoudBody;
            foreach ($bijlagen as $naam => $inhoud) {
                $body .= "--$mix\r\n"
                    . "Content-Type: image/jpeg; name=\"$naam.jpg\"\r\nContent-Transfer-Encoding: base64\r\n"
                    . "Content-Disposition: attachment; filename=\"$naam.jpg\"\r\n\r\n"
                    . chunk_split(base64_encode($inhoud));
            }
            $body .= "--$mix--";
        }
    }
    $koppen[] = 'X-Mailer: boshuispleuntje.nl';
    return @mail(
        $aan,
        mb_encode_mimeheader($onderwerp, 'UTF-8'),
        $body,
        implode("\r\n", $koppen),
        '-f' . MAIL_AFZENDER
    );
}

// Mail met één bijlage (voor de reservekopie)
function stuur_mail_met_bijlage(string $aan, string $onderwerp, string $tekst, string $bestandsnaam, string $inhoud, string $soort = 'application/json'): bool
{
    if (!filter_var($aan, FILTER_VALIDATE_EMAIL)) return false;
    $grens = 'pleuntje-' . bin2hex(random_bytes(12));
    $koppen = [
        'From: ' . mb_encode_mimeheader(MAIL_AFZENDER_NAAM, 'UTF-8') . ' <' . MAIL_AFZENDER . '>',
        'Reply-To: ' . MAIL_MARJOLEIN,
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $grens . '"',
        'X-Mailer: boshuispleuntje.nl',
    ];
    $body = "--$grens\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . str_replace(["\r\n", "\r"], "\n", $tekst) . "\r\n"
        . "--$grens\r\n"
        . "Content-Type: $soort; name=\"$bestandsnaam\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: attachment; filename=\"$bestandsnaam\"\r\n\r\n"
        . chunk_split(base64_encode($inhoud)) . "\r\n"
        . "--$grens--\r\n";
    return @mail($aan, mb_encode_mimeheader($onderwerp, 'UTF-8'), $body, implode("\r\n", $koppen), '-f' . MAIL_AFZENDER);
}

// ---------- Airbnb ----------

function airbnb_link(): ?string
{
    $opgeslagen = lees_json('instellingen.json', []);
    return $opgeslagen['airbnb_link'] ?? null;
}

// Haalt de Airbnb-agenda op (hooguit eens per kwartier) en geeft de boekingen terug.
// Airbnb-agenda, zonder de dagen die Airbnb zelf automatisch dichtzet (te kort tussen twee boekingen,
// te snel na vandaag, te ver vooruit). Die zijn op de site toch al niet te boeken (eigen regels), dus
// ze hoeven niet als "bezet" of als "geblokkeerd in Airbnb" te verschijnen (wens Marjolein, 19 okt 2026).
function airbnb_boekingen(bool $forceer = false): array
{
    $data = airbnb_ophalen($forceer);
    $data['boekingen'] = zonder_automatische_airbnb_blokkades(zonder_teruggekaatste_blokkades($data['boekingen'] ?? []));
    return $data;
}

// ---------- Net vrijgegeven datums (3 dec 2026, wens Marjolein) ----------
// Elke eigen blokkade gaat via agenda.php naar Airbnb; Airbnb zet die dagen dan ook dicht en geeft ze in zijn
// eigen agenda terug als 'Not available'. Gaf Marjolein datums vrij op /beheer, dan bleef dat 'Not available'
// staan tot Airbnb agenda.php opnieuw ophaalde (om de paar uur), en toonde de website de datums nog als bezet.
// Daarom onthouden we vrijgegeven periodes 2 dagen en tellen we Airbnb-'geblokkeerd' binnen die periodes niet mee.
// (Zet ze binnen die 2 dagen precies diezelfde datums zelf dicht in de verhuurmonitor, dan telt dat pas daarna mee.)
const VRIJGEGEVEN_SECONDEN = 2 * 24 * 3600;

function vrijgegeven(): array
{
    $data = lees_json('vrijgegeven.json', null);
    if (!is_array($data)) {
        // Eenmalig: datums die de afgelopen twee weken al vrijgegeven zijn (wel in een reservekopie van de
        // blokkades, nu niet meer), zoals kerst en oud en nieuw op 3 dec 2026.
        $ids = [];
        foreach (blokkades() as $b) $ids[$b['id']] = true;
        $vandaag = date('Y-m-d');
        $lijst = [];
        for ($d = 0; $d <= 14; $d++) {
            $oud = lees_json('reserve-blokkades-' . date('Y-m-d', strtotime("-$d days")) . '.json', []);
            if (!is_array($oud)) continue;
            foreach ($oud as $b) {
                if (!isset($b['id'], $b['aankomst'], $b['vertrek']) || isset($ids[$b['id']]) || $b['vertrek'] <= $vandaag) continue;
                $lijst[$b['id']] = ['aankomst' => $b['aankomst'], 'vertrek' => $b['vertrek'], 'tijd' => time()];
            }
        }
        $data = ['lijst' => array_values($lijst)];
        schrijf_json('vrijgegeven.json', $data);
    }
    // 'blijvend' = Marjolein tikte zelf op Vrijgeven bij 'Dichtgezet in Airbnb': geldt tot de vertrekdatum voorbij is.
    $vandaag = date('Y-m-d');
    return array_values(array_filter($data['lijst'] ?? [], fn($v) => !empty($v['blijvend'])
        ? ($v['vertrek'] ?? '') > $vandaag
        : time() - ($v['tijd'] ?? 0) < VRIJGEGEVEN_SECONDEN));
}

function onthoud_vrijgegeven(string $aankomst, string $vertrek, bool $blijvend = false): void
{
    $lijst = vrijgegeven();
    $lijst[] = ['aankomst' => $aankomst, 'vertrek' => $vertrek, 'tijd' => time()] + ($blijvend ? ['blijvend' => true] : []);
    schrijf_json('vrijgegeven.json', ['lijst' => $lijst]);
}

function zonder_teruggekaatste_blokkades(array $lijst): array
{
    $vrij = [];
    foreach (vrijgegeven() as $v) foreach (nachten($v['aankomst'], $v['vertrek']) as $n) $vrij[$n] = true;
    if (!$vrij) return $lijst;
    $uit = [];
    foreach ($lijst as $b) {
        if ($b['soort'] !== 'geblokkeerd') { $uit[] = $b; continue; }
        // Haal de vrijgegeven nachten eruit; wat overblijft (aaneengesloten stukken) blijft gewoon staan.
        $stuk = null;
        foreach (nachten($b['aankomst'], $b['vertrek']) as $n) {
            if (isset($vrij[$n])) {
                if ($stuk) { $uit[] = $stuk; $stuk = null; }
                continue;
            }
            if ($stuk) $stuk['vertrek'] = volgende_dag($n);
            else $stuk = array_merge($b, ['aankomst' => $n, 'vertrek' => volgende_dag($n)]);
        }
        if ($stuk) $uit[] = $stuk;
    }
    return $uit;
}

function zonder_automatische_airbnb_blokkades(array $lijst): array
{
    $r = regels();
    $vandaag = date('Y-m-d');
    $eersteAankomst = volgende_dag($vandaag, $r['dagenVooraf']);
    $laatsteAankomst = (new DateTimeImmutable($vandaag))->modify("+{$r['maandenVooruit']} months")->format('Y-m-d');
    $verstePunt = volgende_dag($laatsteAankomst, $r['maxNachten']);

    // Begin- en einddatums van al het andere dat bezet is
    $begint = [];
    $eindigt = [];
    foreach (blokkades() as $b) { $begint[$b['aankomst']] = true; $eindigt[$b['vertrek']] = true; }
    foreach ($lijst as $b) { $begint[$b['aankomst']] = true; $eindigt[$b['vertrek']] = true; }

    $uit = [];
    foreach ($lijst as $b) {
        if ($b['soort'] === 'geblokkeerd') {
            // Helemaal vóór de eerste dag waarop je nog kunt aankomen, of helemaal na het verste punt
            if ($b['vertrek'] <= $eersteAankomst || $b['aankomst'] >= $verstePunt) continue;
            // Een gat tussen twee bezette periodes dat korter is dan het minimum aantal nachten
            $start = max($b['aankomst'], $eersteAankomst);
            $linksDicht = $b['aankomst'] <= $eersteAankomst || isset($eindigt[$b['aankomst']]);
            $rechtsDicht = isset($begint[$b['vertrek']]);
            if ($linksDicht && $rechtsDicht && count(nachten($start, $b['vertrek'])) < $r['minNachten']) continue;
        }
        $uit[] = $b;
    }
    return $uit;
}

// Airbnb zet door Marjoleins regel "2 dagen van tevoren boeken" (ingesteld in de verhuurmonitor) elke dag
// de eerstvolgende dagen dicht (vanaf vandaag, of vanaf morgen als vandaag bezet is). Die korte blokkade is geen nieuws en hoeft niet
// als melding op /beheer of in haar Google Agenda te staan (wens Marjolein, 24 okt 2026). Een dag speling,
// omdat Airbnb/de verhuurmonitor soms een dag extra meetelt. De beschikbaarheid op de site verandert niet.
function airbnb_vooraf_dicht(array $b): bool
{
    $vandaag = date('Y-m-d');
    $vooraf = max(regels()['dagenVooraf'], 2);
    // Begint vandaag of in de dagen erna (bijv. morgen, als vandaag nog een gast er is)
    return $b['soort'] === 'geblokkeerd'
        && $b['aankomst'] <= volgende_dag($vandaag, $vooraf)
        && $b['vertrek'] <= volgende_dag($vandaag, $vooraf + 1);
}

function zonder_airbnb_vooraf_dicht(array $lijst): array
{
    return array_values(array_filter($lijst, fn($b) => !airbnb_vooraf_dicht($b)));
}

function airbnb_ophalen(bool $forceer = false): array
{
    $cache = lees_json('airbnb-cache.json', ['opgehaald' => 0, 'boekingen' => [], 'gelukt' => false]);
    $link = airbnb_link();
    if (!$link) return ['boekingen' => [], 'gelukt' => false, 'opgehaald' => 0];

    $verouderd = time() - ($cache['opgehaald'] ?? 0) > AIRBNB_VERVERS_SECONDEN;
    if (!$forceer && !$verouderd) return $cache;

    $tekst = haal_op($link);
    if ($tekst === null || strpos($tekst, 'BEGIN:VCALENDAR') === false) {
        // Ophalen mislukt: gebruik de laatste goede versie en probeer het over een kwartier opnieuw.
        $cache['gelukt'] = false;
        $cache['opgehaald'] = time();
        schrijf_json('airbnb-cache.json', $cache);
        return $cache;
    }

    $nieuw = ['opgehaald' => time(), 'gelukt' => true, 'boekingen' => lees_ical($tekst)];
    schrijf_json('airbnb-cache.json', $nieuw);
    return $nieuw;
}

function haal_op(string $url): ?string
{
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'boshuispleuntje.nl agenda',
    ]);
    $tekst = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($tekst !== false && $code >= 200 && $code < 300) ? $tekst : null;
}

// Leest een iCal-agenda en geeft per afspraak aankomst, vertrek en soort terug.
function lees_ical(string $tekst): array
{
    $tekst = str_replace(["\r\n", "\r"], "\n", $tekst);
    $tekst = preg_replace("/\n[ \t]/", '', $tekst); // samengevouwen regels weer aan elkaar
    $boekingen = [];
    foreach (explode('BEGIN:VEVENT', $tekst) as $i => $blok) {
        if ($i === 0) continue;
        $velden = [];
        foreach (explode("\n", $blok) as $regel) {
            if (!preg_match('/^([A-Z-]+)(?:;[^:]*)?:(.*)$/', $regel, $m)) continue;
            $velden[$m[1]] = $m[2];
        }
        $start = ical_datum($velden['DTSTART'] ?? '');
        $eind = ical_datum($velden['DTEND'] ?? '');
        if (!$start) continue;
        if (!$eind || $eind <= $start) $eind = volgende_dag($start);
        $titel = trim($velden['SUMMARY'] ?? '');
        $item = [
            'aankomst' => $start,
            'vertrek' => $eind,
            'soort' => stripos($titel, 'not available') !== false ? 'geblokkeerd' : 'boeking',
        ];
        // Airbnb zet een link naar de reservering in de omschrijving; alleen dat soort link overnemen
        if (preg_match('~https://(?:www\.)?airbnb\.[a-z.]{2,8}/hosting/reservations/details/[A-Za-z0-9]{4,20}~', $blok, $m)) {
            $item['link'] = $m[0];
        }
        $boekingen[] = $item;
    }
    usort($boekingen, fn($a, $b) => strcmp($a['aankomst'], $b['aankomst']));

    // Airbnb zet dezelfde periode soms twee keer in de agenda. Eén keer is genoeg: een boeking gaat voor
    // een blokkade met dezelfde datums, en een afspraak met reserveringslink voor een zonder.
    $perPeriode = [];
    foreach ($boekingen as $b) {
        $k = $b['aankomst'] . '_' . $b['vertrek'];
        $huidig = $perPeriode[$k] ?? null;
        $score = ($b['soort'] === 'boeking' ? 2 : 0) + (!empty($b['link']) ? 1 : 0);
        $scoreHuidig = $huidig ? (($huidig['soort'] === 'boeking' ? 2 : 0) + (!empty($huidig['link']) ? 1 : 0)) : -1;
        if ($score > $scoreHuidig) $perPeriode[$k] = $b;
    }
    return array_values($perPeriode);
}

function ical_datum(string $waarde): ?string
{
    if (!preg_match('/^(\d{4})(\d{2})(\d{2})/', trim($waarde), $m)) return null;
    $datum = "$m[1]-$m[2]-$m[3]";
    return geldige_datum($datum) ? $datum : null;
}

// ---------- Samen ----------

// Alle bezette nachten: van Marjolein én van Airbnb.
function bezette_nachten(?string $zonderBoeking = null): array
{
    $set = [];
    foreach (blokkades() as $b) {
        foreach (nachten($b['aankomst'], $b['vertrek']) as $n) $set[$n] = true;
    }
    foreach (airbnb_boekingen()['boekingen'] as $b) {
        foreach (nachten($b['aankomst'], $b['vertrek']) as $n) $set[$n] = true;
    }
    // Datums die even vastgehouden worden terwijl iemand aan het betalen is
    foreach (lees_json('boekingen.json', []) as $b) {
        if (($b['status'] ?? '') === 'wacht' && ($b['vasthouden_tot'] ?? 0) > time() && $b['id'] !== $zonderBoeking) {
            foreach (nachten($b['aankomst'], $b['vertrek']) as $n) $set[$n] = true;
        }
    }
    $lijst = array_keys($set);
    sort($lijst);
    $vandaag = date('Y-m-d');
    return array_values(array_filter($lijst, fn($n) => $n >= volgende_dag($vandaag, -1)));
}

function stuur_json($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Taal van de gast (22 okt 2026): de site bestaat ook in het Duits, Engels en Frans.
// Alleen een bekende taalcode wordt bewaard; al het andere telt als Nederlands.
function gast_taal($waarde): string
{
    return in_array($waarde, ['de', 'en', 'fr'], true) ? $waarde : 'nl';
}

// Regel voor de mails aan Marjolein, zodat ze ziet in welke taal de gast de site gebruikte
require_once __DIR__ . '/teller.php';

function taal_regel(string $taal): string
{
    $namen = ['de' => 'Duits', 'en' => 'Engels', 'fr' => 'Frans'];
    return isset($namen[$taal]) ? "Taal van de gast: {$namen[$taal]}\n" : '';
}
