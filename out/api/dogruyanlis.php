<?php
// 1 Doğru 2 Yanlış — oda (çok telefonlu) oyun sunucusu.
// Oda durumu tek JSON satırında; yazmalar iyimser kilitle (surum) yapılır.
// Bağlantı ayarı web kökünün dışında: ~/.optona/db.php (contact.php ile aynı).

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

const CEVRIMICI_SN = 20;       // bu kadar saniye görülmeyen oyuncu çevrimdışı sayılır
const ODA_OMRU_SN = 86400;     // bu kadar süre dokunulmayan oda silinir
const EN_COK_OYUNCU = 16;

function cevap(int $kod, array $govde): never
{
    http_response_code($kod);
    echo json_encode($govde, JSON_UNESCAPED_UNICODE);
    exit;
}
function hata(string $mesaj, int $kod = 400): never { cevap($kod, ['hata' => $mesaj]); }

function db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $cfg = require dirname(__DIR__, 2) . '/.optona/db.php';
    $db = new PDO($cfg['dsn'], $cfg['user'] ?? null, $cfg['pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Durum JSON'u \uXXXX kaçışlı (ASCII) saklanır; bağlantı karakter setinden etkilenmez.
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') $db->exec('SET NAMES utf8mb4');
    $db->exec("CREATE TABLE IF NOT EXISTS dy_odalar (
        kod VARCHAR(8) NOT NULL PRIMARY KEY,
        durum MEDIUMTEXT NOT NULL,
        surum INT NOT NULL DEFAULT 0,
        guncel INT NOT NULL,
        ip VARCHAR(45) NOT NULL DEFAULT ''
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS dy_gorulme (
        kod VARCHAR(8) NOT NULL,
        oyuncu VARCHAR(12) NOT NULL,
        son INT NOT NULL,
        PRIMARY KEY (kod, oyuncu)
    )");
    return $db;
}

function rastgele(int $uz, string $harfler): string
{
    $s = '';
    for ($i = 0; $i < $uz; $i++) $s .= $harfler[random_int(0, strlen($harfler) - 1)];
    return $s;
}
function yeniKod(): string { return rastgele(5, 'ABCDEFGHJKLMNPRSTUVYZ23456789'); }
// Harfle başlar: PHP dizisinde sayısal anahtara dönüşmesin.
function yeniId(): string { return 'o' . rastgele(7, 'abcdefghijkmnpqrstuvwxyz23456789'); }
function yeniToken(): string { return bin2hex(random_bytes(16)); }

function temizAd($ad): string
{
    $ad = trim(preg_replace('/\s+/u', ' ', (string)$ad));
    if ($ad === '') hata('İsim boş olamaz.');
    if (mb_strlen($ad) > 20) $ad = mb_substr($ad, 0, 20);
    return $ad;
}

function odaOku(string $kod): array
{
    $q = db()->prepare('SELECT durum, surum FROM dy_odalar WHERE kod = ?');
    $q->execute([$kod]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) hata('Oda bulunamadı. Kodu kontrol et ya da yeni oda kur.', 404);
    return [json_decode($r['durum'], true), (int)$r['surum']];
}

// Odayı oku, $fn ile değiştir, sürüm tutuyorsa yaz; çakışırsa birkaç kez yeniden dene.
function odaDegistir(string $kod, callable $fn): array
{
    for ($deneme = 0; $deneme < 6; $deneme++) {
        [$d, $surum] = odaOku($kod);
        $sonuc = $fn($d);
        $q = db()->prepare('UPDATE dy_odalar SET durum = ?, surum = surum + 1, guncel = ? WHERE kod = ? AND surum = ?');
        $q->execute([json_encode($d), time(), $kod, $surum]);
        if ($q->rowCount() === 1) return [$d, $sonuc];
        usleep(random_int(20000, 80000));
    }
    hata('Sunucu meşgul, tekrar dene.', 503);
}

function gorulmeYaz(string $kod, string $id): void
{
    $q = db()->prepare('UPDATE dy_gorulme SET son = ? WHERE kod = ? AND oyuncu = ?');
    $q->execute([time(), $kod, $id]);
    if ($q->rowCount() === 0) {
        try {
            db()->prepare('INSERT INTO dy_gorulme (kod, oyuncu, son) VALUES (?, ?, ?)')->execute([$kod, $id, time()]);
        } catch (PDOException $e) { /* aynı anda eklendi */ }
    }
}
function gorulmeler(string $kod): array
{
    $q = db()->prepare('SELECT oyuncu, son FROM dy_gorulme WHERE kod = ?');
    $q->execute([$kod]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

// ---- Oyun kuralları ----

function oyuncuBul(array $d, string $id): ?int
{
    foreach ($d['oyuncular'] as $i => $o) if ($o['id'] === $id) return $i;
    return null;
}
// Token sahibini bulur. Oyun başladıktan sonra katılmak isteyip onay bekleyenler [-1, kayıt] döner (kayıtta 'bekleyen' => true).
function kimlik(array $d, string $tok): array
{
    if ($tok === '') hata('Bu odada değilsin. Yeniden katıl.', 403);
    foreach ($d['oyuncular'] as $i => $o) if (hash_equals($o['tok'], $tok)) return [$i, $o];
    foreach ($d['bekleyenler'] ?? [] as $b) {
        if (!hash_equals($b['tok'], $tok)) continue;
        if (!empty($b['reddedildi'])) hata('Odayı kuran katılma isteğini kabul etmedi.', 403);
        return [-1, $b + ['bekleyen' => true]];
    }
    hata('Bu odada değilsin. Yeniden katıl.', 403);
}
function bekleyenler(array $d): array { return array_values(array_filter($d['bekleyenler'] ?? [], fn($b) => empty($b['reddedildi']))); }
function etkin(array $d): array { return array_values(array_filter($d['oyuncular'], fn($o) => empty($o['ayrildi']))); }
// Anlatım sırası düz bir listedir: [{id, tur}], tur = kaçıncı el (0 tabanlı). sira bu listedeki yerdir.
function anlatanId(array $d): ?string { return $d['anlatimlar'][$d['sira']]['id'] ?? null; }
function toplamAnlatim(array $d): int { return count($d['anlatimlar'] ?? []); }
// Sonradan katılanı, şu anki el de dahil kalan her elin sonuna ekler.
function anlatimlaraEkle(array &$d, string $id): void
{
    if (!in_array($d['asama'], ['yaz', 'oyla', 'sonuc'], true)) return;
    $simdiki = $d['anlatimlar'][$d['sira']]['tur'] ?? 0;
    for ($el = $simdiki; $el < $d['tur']; $el++) {
        $son = -1;
        foreach ($d['anlatimlar'] as $i => $a) if ($a['tur'] === $el) $son = $i;
        $yer = $son === -1 ? count($d['anlatimlar']) : $son + 1;
        array_splice($d['anlatimlar'], $yer, 0, [['id' => $id, 'tur' => $el]]);
    }
}
function ayrildiMi(array $d, string $id): bool
{
    $i = oyuncuBul($d, $id);
    return $i === null || !empty($d['oyuncular'][$i]['ayrildi']);
}
// Ayrılmış oyuncuların sırasını atlayarak yeni anlatıma geç.
function anlatimaGec(array &$d): void
{
    while ($d['sira'] < toplamAnlatim($d) && ayrildiMi($d, anlatanId($d))) $d['sira']++;
    if ($d['sira'] >= toplamAnlatim($d) || count(etkin($d)) < 2) { $d['asama'] = 'bitti'; return; }
    $d['asama'] = 'yaz';
    $d['cumleler'] = null;
    $d['hedef'] = null;
    $d['dizilim'] = [0, 1, 2];
    $d['oylar'] = new stdClass();
}
function tahminciIdleri(array $d): array
{
    $a = anlatanId($d);
    return array_values(array_map(fn($o) => $o['id'], array_filter(etkin($d), fn($o) => $o['id'] !== $a)));
}
function oylarDizi(array $d): array { return (array)($d['oylar'] ?? []); }
function herkesOyladiMi(array $d): bool
{
    $oy = oylarDizi($d);
    foreach (tahminciIdleri($d) as $id) if (!array_key_exists($id, $oy)) return false;
    return true;
}
function acikla(array &$d): void
{
    if ($d['asama'] !== 'oyla') return;
    $hedefS = array_search($d['hedef'], $d['dizilim'], true);
    $ai = oyuncuBul($d, anlatanId($d));
    $kazanc = [];
    foreach (oylarDizi($d) as $id => $s) {
        $i = oyuncuBul($d, (string)$id);
        if ($i === null) continue;
        if ($s === $hedefS) { $d['oyuncular'][$i]['puan']++; $d['oyuncular'][$i]['bilme']++; }
        elseif ($ai !== null) { $d['oyuncular'][$ai]['puan']++; $d['oyuncular'][$ai]['kandirma']++; }
    }
    $d['asama'] = 'sonuc';
}

// Oyuncuya gösterilecek görünüm (gizli bilgiler süzülür).
function gorunum(array $d, string $benId, string $kod, int $surum): array
{
    $gor = gorulmeler($kod);
    $simdi = time();
    $anlatan = in_array($d['asama'], ['yaz', 'oyla', 'sonuc'], true) ? anlatanId($d) : null;
    $oy = oylarDizi($d);
    $acik = $d['asama'] === 'sonuc';
    $oyuncular = array_map(fn($o) => [
        'id' => $o['id'], 'ad' => $o['ad'], 'puan' => $o['puan'], 'bilme' => $o['bilme'], 'kandirma' => $o['kandirma'],
        'ayrildi' => !empty($o['ayrildi']),
        'cevrimici' => isset($gor[$o['id']]) && $simdi - (int)$gor[$o['id']] <= CEVRIMICI_SN,
        'oyVerdi' => array_key_exists($o['id'], $oy),
        'oy' => $acik && array_key_exists($o['id'], $oy) ? $oy[$o['id']] : null,
    ], $d['oyuncular']);
    $v = [
        'kod' => $kod, 'surum' => $surum, 'ben' => $benId, 'yonetici' => $d['yonetici'],
        'kural' => $d['kural'], 'mod' => $d['mod'], 'tur' => $d['tur'], 'asama' => $d['asama'],
        'sira' => $d['sira'], 'toplam' => toplamAnlatim($d), 'anlatan' => $anlatan,
        'el' => ($d['anlatimlar'][$d['sira']]['tur'] ?? 0) + 1,
        'oyuncular' => $oyuncular,
        'benimOyum' => $oy[$benId] ?? null,
        'cumleler' => null, 'hedefS' => null,
        'bekliyor' => false, 'bekleyenler' => [],
    ];
    $bek = bekleyenler($d);
    foreach ($bek as $b) if ($b['id'] === $benId) $v['bekliyor'] = true;
    // Bekleyen biri yalnızca odanın durumunu görür; cümleleri onaylanınca görür.
    if ($v['bekliyor']) return $v;
    if ($d['yonetici'] === $benId) $v['bekleyenler'] = array_map(fn($b) => [
        'id' => $b['id'], 'ad' => $b['ad'],
        'cevrimici' => isset($gor[$b['id']]) && $simdi - (int)$gor[$b['id']] <= CEVRIMICI_SN,
    ], $bek);
    if (in_array($d['asama'], ['oyla', 'sonuc'], true)) {
        $v['cumleler'] = $d['mod'] === 'sesli' ? null : array_map(fn($g) => $d['cumleler'][$g], $d['dizilim']);
        $v['numaralar'] = array_map(fn($g) => $g + 1, $d['dizilim']);
        if ($acik || $benId === $anlatan) $v['hedefS'] = array_search($d['hedef'], $d['dizilim'], true);
    }
    return $v;
}

// ---- İstek ----

if ($_SERVER['REQUEST_METHOD'] !== 'POST') hata('POST bekleniyor.', 405);
$girdi = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($girdi)) hata('Geçersiz istek.');
$is = (string)($girdi['is'] ?? '');
$kod = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($girdi['kod'] ?? '')));
$tok = (string)($girdi['tok'] ?? '');
$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);

try {
    if ($is === 'olustur') {
        $db = db();
        $db->prepare('DELETE FROM dy_odalar WHERE guncel < ?')->execute([time() - ODA_OMRU_SN]);
        $db->prepare('DELETE FROM dy_gorulme WHERE son < ?')->execute([time() - ODA_OMRU_SN]);
        $q = $db->prepare('SELECT COUNT(*) FROM dy_odalar WHERE ip = ? AND guncel > ?');
        $q->execute([$ip, time() - 3600]);
        if ((int)$q->fetchColumn() >= 30) hata('Çok fazla oda kuruldu, biraz sonra dene.', 429);

        $ad = temizAd($girdi['ad'] ?? '');
        $id = yeniId();
        $token = yeniToken();
        $d = [
            'kural' => ($girdi['kural'] ?? '') === 'yalan' ? 'yalan' : 'dogru',
            'mod' => ($girdi['mod'] ?? '') === 'sesli' ? 'sesli' : 'yaz',
            'tur' => max(1, min(5, (int)($girdi['tur'] ?? 2))),
            'asama' => 'lobi', 'sira' => 0, 'anlatimlar' => [], 'bekleyenler' => [], 'yonetici' => $id,
            'oyuncular' => [['id' => $id, 'tok' => $token, 'ad' => $ad, 'puan' => 0, 'bilme' => 0, 'kandirma' => 0]],
            'cumleler' => null, 'hedef' => null, 'dizilim' => [0, 1, 2], 'oylar' => new stdClass(),
        ];
        for ($i = 0; $i < 10; $i++) {
            $kod = yeniKod();
            try {
                $db->prepare('INSERT INTO dy_odalar (kod, durum, surum, guncel, ip) VALUES (?, ?, 0, ?, ?)')
                   ->execute([$kod, json_encode($d), time(), $ip]);
                gorulmeYaz($kod, $id);
                cevap(200, ['kod' => $kod, 'tok' => $token, 'gorunum' => gorunum($d, $id, $kod, 0)]);
            } catch (PDOException $e) { /* kod çakıştı, yenisini dene */ }
        }
        hata('Oda kurulamadı, tekrar dene.', 500);
    }

    if ($kod === '') hata('Oda kodu gerekli.');

    if ($is === 'katil') {
        $ad = temizAd($girdi['ad'] ?? '');
        [$d, $sonuc] = odaDegistir($kod, function (array &$d) use ($ad, $tok) {
            $d['bekleyenler'] = $d['bekleyenler'] ?? [];
            // Aynı cihaz yeniden katılıyorsa (token) eski kaydı ver
            if ($tok !== '') {
                foreach ($d['oyuncular'] as $o) if (hash_equals($o['tok'], $tok) && empty($o['ayrildi'])) return [$o['id'], $o['tok']];
                foreach (bekleyenler($d) as $b) if (hash_equals($b['tok'], $tok)) return [$b['id'], $b['tok']];
            }
            $kucuk = mb_strtolower($ad, 'UTF-8');
            foreach (array_merge(etkin($d), bekleyenler($d)) as $o) {
                if (mb_strtolower($o['ad'], 'UTF-8') === $kucuk) hata('Bu isim odada var, başka bir isim yaz.', 409);
            }
            if (count(etkin($d)) + count(bekleyenler($d)) >= EN_COK_OYUNCU) hata('Oda dolu.', 409);
            $id = yeniId();
            $t = yeniToken();
            if ($d['asama'] === 'lobi') {
                $d['oyuncular'][] = ['id' => $id, 'tok' => $t, 'ad' => $ad, 'puan' => 0, 'bilme' => 0, 'kandirma' => 0];
            } else {
                // Oyun başladıysa (ya da bittiyse) odayı kuranın onayını bekler
                if (count(bekleyenler($d)) >= 8) hata('Çok fazla katılma isteği var, biraz sonra dene.', 409);
                $d['bekleyenler'][] = ['id' => $id, 'tok' => $t, 'ad' => $ad, 'zaman' => time()];
            }
            return [$id, $t];
        });
        [$id, $t] = $sonuc;
        gorulmeYaz($kod, $id);
        [$d, $surum] = odaOku($kod);
        cevap(200, ['kod' => $kod, 'tok' => $t, 'gorunum' => gorunum($d, $id, $kod, $surum)]);
    }

    if ($is === 'durum') {
        [$d, $surum] = odaOku($kod);
        [, $ben] = kimlik($d, $tok);
        gorulmeYaz($kod, $ben['id']);
        // Yönetici uzun süredir yoksa yöneticiliği isteyen çevrimiçi oyuncuya ver.
        $gor = gorulmeler($kod);
        $yon = $d['yonetici'];
        $yonYok = ayrildiMi($d, $yon) || !isset($gor[$yon]) || time() - (int)$gor[$yon] > 120;
        if ($yonYok && $yon !== $ben['id'] && empty($ben['ayrildi']) && empty($ben['bekleyen'])) {
            [$d] = odaDegistir($kod, function (array &$d) use ($ben, $yon) { if ($d['yonetici'] === $yon) $d['yonetici'] = $ben['id']; });
            [$d, $surum] = odaOku($kod);
        }
        cevap(200, ['gorunum' => gorunum($d, $ben['id'], $kod, $surum)]);
    }

    // Değiştiren işlemler
    [$d, $benId] = odaDegistir($kod, function (array &$d) use ($is, $tok, $girdi) {
        [$bi, $ben] = kimlik($d, $tok);
        $benId = $ben['id'];
        $yonetici = $d['yonetici'] === $benId;
        $anlatan = anlatanId($d);

        // Onay bekleyen yalnızca isteğini geri çekebilir
        if (!empty($ben['bekleyen'])) {
            if ($is !== 'ayril') hata('Odayı kuranın onayını bekliyorsun.', 409);
            $d['bekleyenler'] = array_values(array_filter($d['bekleyenler'], fn($b) => $b['id'] !== $benId));
            return $benId;
        }

        switch ($is) {
            case 'kabul':
            case 'reddet':
                if (!$yonetici) hata('Katılma isteklerine odayı kuran karar verir.', 403);
                $bid = (string)($girdi['oyuncu'] ?? '');
                $bulundu = null;
                foreach ($d['bekleyenler'] ?? [] as $i => $b) if ($b['id'] === $bid && empty($b['reddedildi'])) $bulundu = $i;
                if ($bulundu === null) hata('Bu katılma isteği artık yok.', 409);
                $b = $d['bekleyenler'][$bulundu];
                if ($is === 'reddet') { $d['bekleyenler'][$bulundu]['reddedildi'] = true; break; }
                if (count(etkin($d)) >= EN_COK_OYUNCU) hata('Oda dolu.', 409);
                array_splice($d['bekleyenler'], $bulundu, 1);
                $d['oyuncular'][] = ['id' => $b['id'], 'tok' => $b['tok'], 'ad' => $b['ad'], 'puan' => 0, 'bilme' => 0, 'kandirma' => 0, 'gec' => true];
                anlatimlaraEkle($d, $b['id']);
                break;

            case 'ayar':
                if (!$yonetici) hata('Ayarları yalnızca odayı kuran değiştirebilir.', 403);
                if ($d['asama'] !== 'lobi' && $d['asama'] !== 'bitti') hata('Oyun sürerken ayar değişmez.', 409);
                if (isset($girdi['kural'])) $d['kural'] = $girdi['kural'] === 'yalan' ? 'yalan' : 'dogru';
                if (isset($girdi['mod'])) $d['mod'] = $girdi['mod'] === 'sesli' ? 'sesli' : 'yaz';
                if (isset($girdi['tur'])) $d['tur'] = max(1, min(5, (int)$girdi['tur']));
                break;

            case 'cikar':
                if (!$yonetici) hata('Yalnızca odayı kuran oyuncu çıkarabilir.', 403);
                $hi = oyuncuBul($d, (string)($girdi['oyuncu'] ?? ''));
                if ($hi === null || $hi === $bi) hata('Oyuncu bulunamadı.');
                if ($d['asama'] === 'lobi') array_splice($d['oyuncular'], $hi, 1);
                else {
                    $d['oyuncular'][$hi]['ayrildi'] = true;
                    if ($d['asama'] === 'yaz' && anlatanId($d) === $d['oyuncular'][$hi]['id']) { $d['sira']++; anlatimaGec($d); }
                    elseif ($d['asama'] === 'oyla' && herkesOyladiMi($d)) acikla($d);
                }
                break;

            case 'ayril':
                if ($d['asama'] === 'lobi') array_splice($d['oyuncular'], $bi, 1);
                else {
                    $d['oyuncular'][$bi]['ayrildi'] = true;
                    if ($d['asama'] === 'yaz' && $anlatan === $benId) { $d['sira']++; anlatimaGec($d); }
                    elseif ($d['asama'] === 'oyla' && $anlatan !== $benId && herkesOyladiMi($d)) acikla($d);
                }
                if ($yonetici) {
                    $kalan = etkin($d);
                    if ($kalan) $d['yonetici'] = $kalan[0]['id'];
                }
                break;

            case 'baslat':
                if (!$yonetici) hata('Oyunu odayı kuran başlatır.', 403);
                if ($d['asama'] !== 'lobi' && $d['asama'] !== 'bitti') hata('Oyun zaten sürüyor.', 409);
                $d['oyuncular'] = array_values(array_filter($d['oyuncular'], fn($o) => empty($o['ayrildi'])));
                if (count($d['oyuncular']) < 2) hata('En az 2 oyuncu gerekli.', 409);
                foreach ($d['oyuncular'] as &$o) { $o['puan'] = 0; $o['bilme'] = 0; $o['kandirma'] = 0; }
                unset($o);
                $ids = array_map(fn($o) => $o['id'], $d['oyuncular']);
                shuffle($ids);
                $d['anlatimlar'] = [];
                for ($el = 0; $el < $d['tur']; $el++) foreach ($ids as $id) $d['anlatimlar'][] = ['id' => $id, 'tur' => $el];
                $d['sira'] = 0;
                anlatimaGec($d);
                break;

            case 'yaz':
                if ($d['asama'] !== 'yaz' || $anlatan !== $benId) hata('Şu an sıra sende değil.', 409);
                $hedef = (int)($girdi['hedef'] ?? -1);
                if ($hedef < 0 || $hedef > 2) hata('Hangisinin ' . ($d['kural'] === 'yalan' ? 'yanlış' : 'doğru') . ' olduğunu işaretle.');
                if ($d['mod'] === 'yaz') {
                    $c = $girdi['cumleler'] ?? null;
                    if (!is_array($c) || count($c) !== 3) hata('Üç cümle gerekli.');
                    $c = array_map(fn($x) => mb_substr(trim((string)$x), 0, 200), array_values($c));
                    foreach ($c as $x) if ($x === '') hata('Üç cümlenin hepsini yaz.');
                    $d['cumleler'] = $c;
                    $dz = [0, 1, 2];
                    shuffle($dz);
                    $d['dizilim'] = $dz;
                } else {
                    $d['cumleler'] = null;
                    $d['dizilim'] = [0, 1, 2];
                }
                $d['hedef'] = $hedef;
                $d['oylar'] = new stdClass();
                $d['asama'] = 'oyla';
                break;

            case 'geriAl':
                if ($d['asama'] !== 'oyla' || $anlatan !== $benId) hata('Şu an geri alınamaz.', 409);
                if (count(oylarDizi($d)) > 0) hata('Oy verilmeye başlandı, artık değiştirilemez.', 409);
                $d['asama'] = 'yaz';
                break;

            case 'oy':
                if ($d['asama'] !== 'oyla') hata('Şu an oylama yok.', 409);
                if ($anlatan === $benId) hata('Kendi cümlelerine oy veremezsin.', 409);
                if (!empty($ben['ayrildi'])) hata('Oyundan ayrıldın.', 409);
                $s = (int)($girdi['s'] ?? -1);
                if ($s < 0 || $s > 2) hata('Geçersiz seçim.');
                $oy = oylarDizi($d);
                $oy[$benId] = $s;
                $d['oylar'] = (object)$oy;
                if (herkesOyladiMi($d)) acikla($d);
                break;

            case 'ac':
                if ($d['asama'] !== 'oyla') hata('Şu an açılacak bir şey yok.', 409);
                if (!$yonetici && $anlatan !== $benId) hata('Yalnızca anlatan ya da odayı kuran açabilir.', 403);
                if (count(oylarDizi($d)) === 0) hata('Henüz kimse oy vermedi.', 409);
                acikla($d);
                break;

            case 'sonraki':
                if ($d['asama'] !== 'sonuc') hata('Önce sonuç açılmalı.', 409);
                if (!$yonetici && $anlatan !== $benId) hata('Sıradakine anlatan ya da odayı kuran geçer.', 403);
                $d['sira']++;
                anlatimaGec($d);
                break;

            case 'atla':
                if (!$yonetici) hata('Turu yalnızca odayı kuran atlayabilir.', 403);
                if ($d['asama'] !== 'yaz') hata('Şu an atlanamaz.', 409);
                $d['sira']++;
                anlatimaGec($d);
                break;

            case 'bitir':
                if (!$yonetici) hata('Oyunu yalnızca odayı kuran bitirebilir.', 403);
                $d['asama'] = 'bitti';
                break;

            case 'lobiye':
                if (!$yonetici) hata('Yalnızca odayı kuran yapabilir.', 403);
                if ($d['asama'] !== 'bitti') hata('Önce oyun bitmeli.', 409);
                $d['oyuncular'] = array_values(array_filter($d['oyuncular'], fn($o) => empty($o['ayrildi'])));
                foreach ($d['oyuncular'] as &$o) { $o['puan'] = 0; $o['bilme'] = 0; $o['kandirma'] = 0; }
                unset($o);
                $d['asama'] = 'lobi';
                $d['sira'] = 0;
                $d['anlatimlar'] = [];
                break;

            default:
                hata('Bilinmeyen işlem.');
        }
        return $benId;
    });
    [$d, $surum] = odaOku($kod);
    cevap(200, ['gorunum' => gorunum($d, $benId, $kod, $surum)]);
} catch (PDOException $e) {
    error_log('dogruyanlis: ' . $e->getMessage());
    hata('Sunucu hatası, tekrar dene.', 500);
}
