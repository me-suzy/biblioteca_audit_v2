<?php
/**
 * Audit al linkurilor PDF - PHP 8.1+, extensii curl, dom, libxml.
 * Rulare: php audit.php pages.txt [raport.csv]
 * pages.txt: cate un URL de pagina sau sitemap.xml per linie.
 * Rulati doar cu permisiunea administratorului; limitati frecventa cererilor.
 */
declare(strict_types=1);
set_time_limit(0);
ini_set('memory_limit', '256M');

const HOST = 'biblioteca-digitala.ro';
const DELAY_US = 350000; // 350 ms pauza intre cereri
const MAX_PAGES = 100000;
const MAX_SITEMAPS = 200;
const MAX_RESPONSE = 2000000; // 2MB pentru HTML/XML; PDF: max 64KB
const UA = 'BibliotecaLinkAudit/1.0 (+contactati administratorul site-ului)';

$input = $argv[1] ?? 'pages.txt';
$output = $argv[2] ?? 'raport_linkuri.csv';
if (!is_file($input)) { fwrite(STDERR, "Nu gasesc fisierul de intrare: $input\n"); exit(1); }
$seeds = array_values(array_filter(array_map('trim', file($input, FILE_IGNORE_NEW_LINES) ?: []), fn($v) => $v !== '' && !str_starts_with($v, '#')));

function allowed(string $url): bool {
    $p = parse_url($url);
    return is_array($p) && strtolower($p['scheme'] ?? '') === 'https' && strtolower($p['host'] ?? '') === HOST;
}
function absUrl(string $href, string $base): ?string {
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || preg_match('~^(javascript:|data:|mailto:|#)~i', $href)) return null;
    if (preg_match('~^https?://~i', $href)) return $href;
    if (str_starts_with($href, '//')) return 'https:' . $href;
    $bp = parse_url($base);
    if (!isset($bp['scheme'], $bp['host'])) return null;
    $root = $bp['scheme'].'://'.$bp['host'];
    if (str_starts_with($href, '/')) $path = $href;
    elseif (str_starts_with($href, '?')) $path = ($bp['path'] ?? '/') . $href;
    else $path = rtrim(dirname($bp['path'] ?? '/'), '/') . '/' . $href;
    $bits = explode('/', $path);
    $clean = [];
    foreach ($bits as $b) { if ($b === '..') array_pop($clean); elseif ($b !== '.') $clean[] = $b; }
    return $root.implode('/', $clean);
}
function fetch(string $url, int $limit = MAX_RESPONSE, bool $pdf = false): array {
    usleep(DELAY_US);
    $buf = ''; $truncated = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => UA,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => ['Accept: '.($pdf ? 'application/pdf,*/*;q=0.5' : 'text/html,application/xml,text/xml,*/*;q=0.5')],
        CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use (&$buf, &$truncated, $limit): int {
            $space = $limit - strlen($buf);
            if ($space <= 0) { $truncated = true; return 0; }
            $buf .= substr($data, 0, $space);
            if (strlen($data) > $space) { $truncated = true; return 0; }
            return strlen($data);
        },
    ]);
    if ($pdf) curl_setopt($ch, CURLOPT_RANGE, '0-65535');
    curl_exec($ch);
    $error = curl_error($ch); $errno = curl_errno($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    // CURLE_WRITE_ERROR e asteptat atunci cand serverul ignora Range si oprim transferul dupa limita.
    if ($truncated && $errno === CURLE_WRITE_ERROR) { $error = ''; $errno = 0; }
    return compact('code','type','final','buf','error','errno','truncated');
}
function isDownload(string $url): bool {
    $path = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
    $query = strtolower(parse_url($url, PHP_URL_QUERY) ?? '');
    return str_ends_with($path, '.pdf') || (str_ends_with($path, '/dl.asp') && str_contains($query, 'filename='));
}
function extractDownloads(string $html, string $page): array {
    $found = [];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);
    foreach ($xpath->query('//*[@href or @src or @onclick or @data-url or @data-href]') as $node) {
        foreach (['href','src','onclick','data-url','data-href'] as $a) {
            if (!$node->hasAttribute($a)) continue;
            $v = $node->getAttribute($a);
            if ($a === 'onclick') {
                if (preg_match_all('~(?:https?://[^\s\'"<>]+|/[^\s\'"<>]+|[\w./-]+/dl\.asp\?[^\s\'"<>]+)~i', $v, $m)) {
                    foreach ($m[0] as $fragment) { $u = absUrl($fragment, $page); if ($u && allowed($u) && isDownload($u)) $found[$u] = true; }
                }
            } else { $u = absUrl($v, $page); if ($u && allowed($u) && isDownload($u)) $found[$u] = true; }
        }
    }
    // Pentru site-uri care tin adresele de descarcare in scripturi sau atribute JS.
    if (preg_match_all('~(?:https?://[^\s\'"<>]+|/[^\s\'"<>]+|[\w./-]+/dl\.asp\?)[^\s\'"<>]*?filename=[^\s\'"<>\\)]+~i', $html, $matches)) {
        foreach ($matches[0] as $fragment) {
            $u = absUrl(rtrim($fragment, ');,'), $page);
            if ($u && allowed($u) && isDownload($u)) $found[$u] = true;
        }
    }
    return array_keys($found);
}
function pdfName(string $url): string {
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);
    return (string)($q['filename'] ?? basename(parse_url($url, PHP_URL_PATH) ?? ''));
}
function suggestion(string $url): string {
    $name = pdfName($url);
    if (preg_match('/\.pd$/i', $name)) {
        return preg_replace('/\.pd(?=(&|$))/i', '.pdf', $url) ?? '';
    }
    return '';
}
function auditLink(string $url): array {
    $r = fetch($url, 65536, true);
    $signature = str_starts_with($r['buf'], '%PDF-');
    $status = 'OK'; $detail = 'PDF confirmat prin semnatura';
    if ($r['errno']) { $status='EROARE_RETEA'; $detail=$r['error']; }
    elseif (!in_array($r['code'], [200, 206], true)) { $status='HTTP_'.$r['code']; $detail='Raspuns HTTP nevalid'; }
    elseif (!$signature) { $status='NU_E_PDF'; $detail='Raspunsul nu incepe cu %PDF- (posibil HTML/eroare)'; }
    $name = pdfName($url);
    $suggested = suggestion($url);
    if ($status === 'OK' && preg_match('/\.pd$/i', $name)) {
        $status = 'EXTENSIE_SUSPECTA'; $detail = 'PDF accesibil, dar numele cerut se termina in .pd';
    }
    return [$status, $r['code'], $r['type'], $r['final'], $detail, $suggested];
}

$pages = []; $sitemaps = []; $queuedMaps = []; $directLinks = [];
foreach ($seeds as $seed) {
    if (!allowed($seed)) { fwrite(STDERR, "Ignor URL din afara domeniului permis: $seed\n"); continue; }
    if (preg_match('~\.xml(?:\?|$)~i', $seed)) $queuedMaps[$seed] = true;
    elseif (isDownload($seed)) $directLinks[$seed] = true;
    else $pages[$seed] = true;
}
while ($queuedMaps && count($sitemaps) < MAX_SITEMAPS && count($pages) < MAX_PAGES) {
    $map = array_key_first($queuedMaps); unset($queuedMaps[$map]);
    if (isset($sitemaps[$map])) continue;
    $sitemaps[$map] = true;
    $r = fetch($map);
    if ($r['code'] !== 200 || $r['errno']) { fwrite(STDERR, "Sitemap inaccesibil: $map (HTTP {$r['code']})\n"); continue; }
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($r['buf'], 'SimpleXMLElement', LIBXML_NONET);
    libxml_clear_errors();
    if (!$xml) { fwrite(STDERR, "Sitemap invalid: $map\n"); continue; }
    $isIndex = strtolower($xml->getName()) === 'sitemapindex';
    foreach ($xml->children() as $entry) {
        $u = trim((string)$entry->loc);
        if (!allowed($u)) continue;
        if ($isIndex) $queuedMaps[$u] = true;
        else { $pages[$u] = true; if (count($pages) >= MAX_PAGES) break; }
    }
}

$fp = fopen($output, 'wb');
if (!$fp) { fwrite(STDERR, "Nu pot crea raportul: $output\n"); exit(1); }
fwrite($fp, "\xEF\xBB\xBF"); // UTF-8 BOM pentru Excel
fputcsv($fp, ['pagina_publicatie','link_descarcare','status','http','content_type','url_final','detalii','corectie_probabila'], ';');
$seen = []; $bad = 0; $total = 0; $pagesDone = 0;
foreach (array_keys($directLinks) as $url) {
    $result = auditLink($url); $seen[$url] = $result; $total++;
    [$status,$http,$type,$final,$detail,$suggested] = $result;
    if ($status !== 'OK') { fputcsv($fp, ['Link direct introdus in pages.txt',$url,$status,$http,$type,$final,$detail,$suggested], ';'); $bad++; }
}

foreach (array_keys($pages) as $page) {
    $pagesDone++;
    $r = fetch($page);
    if ($r['errno'] || $r['code'] !== 200) {
        fputcsv($fp, [$page,'','PAGINA_INACCESIBILA',$r['code'],$r['type'],$r['final'],$r['error'] ?: 'Pagina nu poate fi citita',''], ';');
        $bad++; continue;
    }
    foreach (extractDownloads($r['buf'], $page) as $url) {
        if (isset($seen[$url])) { // raporteaza si pagina curenta, fara a re-verifica acelasi link
            $result = $seen[$url];
        } else {
            $result = auditLink($url); $seen[$url] = $result; $total++;
        }
        [$status,$http,$type,$final,$detail,$suggested] = $result;
        if ($status !== 'OK') { fputcsv($fp, [$page,$url,$status,$http,$type,$final,$detail,$suggested], ';'); $bad++; }
    }
    if ($pagesDone % 50 === 0) fwrite(STDERR, "Pagini verificate: $pagesDone / ".count($pages).", linkuri unice: $total, probleme raportate: $bad\n");
}
fclose($fp);
fwrite(STDOUT, "Finalizat. Pagini: $pagesDone; descarcari unice verificate: $total; randuri cu probleme: $bad. Raport: $output\n");
if (!$pages) fwrite(STDERR, "ATENTIE: nu am descoperit pagini. Introduceti URL-urile publicatiilor in pages.txt sau oferiti un sitemap functional.\n");
