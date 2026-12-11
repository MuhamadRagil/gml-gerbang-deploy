<?php
// Handler form permintaan penawaran. PHP 7.4+. Tanpa database dan tanpa log di folder web.

ini_set('display_errors', '0');

const KE = 'admin@gerbangmulialestari.com';
const DARI = 'no-reply@gerbangmulialestari.com';
const PRODUK = ['UCO' => 'Used cooking oil', 'CPO' => 'Crude palm oil', 'PAO' => 'Palm acid oil'];
const BATAS_PER_JAM = 5;
const MIN_MILIDETIK = 3000;

$mintaJson = strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function selesai(int $status, bool $ok, string $pesan): void
{
    global $mintaJson;
    if ($mintaJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $ok, 'message' => $pesan]);
    } else {
        // Tanpa JS: kembali ke halaman; pesan ditampilkan lewat CSS :target.
        header('Location: /#build?' . ($ok ? 'sent=1' : 'error=1'), true, 303);
    }
    exit;
}

// Nilai teks dari POST; array atau tipe lain dianggap tidak sah (null).
function isian(string $nama): ?string
{
    $nilai = $_POST[$nama] ?? '';
    return is_string($nilai) ? $nilai : null;
}

// Daftar tujuan dibaca dari site-config di index.html supaya cukup diubah di satu tempat.
function daftarTujuan(): array
{
    $html = (string) @file_get_contents(__DIR__ . '/index.html');
    if (!preg_match('~<script type="application/json" id="site-config">(.*?)</script>~s', $html, $cocok)) {
        return [];
    }
    $config = json_decode($cocok[1], true);
    return is_array($config['destinations'] ?? null) ? $config['destinations'] : [];
}

// Maksimal BATAS_PER_JAM pengiriman per IP; penghitung disimpan di folder sementara sistem.
function melewatiBatas(string $ip): bool
{
    $berkas = sys_get_temp_dir() . '/gml-rate-' . hash('sha256', $ip);
    $f = @fopen($berkas, 'c+');
    if ($f === false) {
        return false; // Jangan tolak pembeli hanya karena folder sementara bermasalah.
    }
    flock($f, LOCK_EX);
    $sekarang = time();
    $catatan = array_filter(
        array_map('intval', explode("\n", (string) stream_get_contents($f))),
        function ($waktu) use ($sekarang) {
            return $waktu > $sekarang - 3600;
        }
    );
    $penuh = count($catatan) >= BATAS_PER_JAM;
    if (!$penuh) {
        $catatan[] = $sekarang;
    }
    ftruncate($f, 0);
    rewind($f);
    fwrite($f, implode("\n", $catatan));
    flock($f, LOCK_UN);
    fclose($f);
    return $penuh;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

$sukses = 'Request sent.';

// Honeypot: balas sukses palsu tanpa mengirim.
if (isian('website') !== '') {
    selesai(200, true, $sukses);
}

$data = [];
foreach (['product', 'qty', 'destination', 'name', 'company', 'email', 'elapsed'] as $kunci) {
    $nilai = isian($kunci);
    // Tolak CR/LF sebelum trim: cegah header injection.
    if ($nilai === null || strpbrk($nilai, "\r\n\0") !== false) {
        selesai(422, false, "Remove line breaks or unusual characters from the {$kunci} field.");
    }
    $data[$kunci] = trim($nilai);
}

// "elapsed" kosong = tanpa JavaScript; honeypot dan rate limit tetap berlaku.
if ($data['elapsed'] !== '' && (!ctype_digit($data['elapsed']) || (int) $data['elapsed'] < MIN_MILIDETIK)) {
    selesai(422, false, 'The form was sent too quickly. Wait a few seconds, then send again.');
}
if (!isset(PRODUK[$data['product']])) {
    selesai(422, false, 'Choose a product from the list.');
}
if (!ctype_digit($data['qty']) || (int) $data['qty'] < 100 || (int) $data['qty'] > 1800) {
    selesai(422, false, 'Choose a quantity between 100 and 1,800 MT.');
}
$tujuan = daftarTujuan();
if (!$tujuan) {
    selesai(500, false, 'Your request was not sent because of a setup problem on our website. Please email ' . KE . '.');
}
if (!in_array($data['destination'], $tujuan, true)) {
    selesai(422, false, 'Choose a destination from the list.');
}
// Flag /u sekaligus menolak teks yang bukan UTF-8.
if (!preg_match('/^.{1,100}$/u', $data['name'])) {
    selesai(422, false, 'Enter your name (up to 100 characters).');
}
if (!preg_match('/^.{0,120}$/u', $data['company'])) {
    selesai(422, false, 'Company name can be up to 120 characters.');
}
if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
    selesai(422, false, 'Enter a valid email address, like name@company.com.');
}

$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
if (melewatiBatas($ip)) {
    selesai(429, false, 'Too many requests from your connection. Please try again in an hour, or email ' . KE . '.');
}

$jumlah = number_format((int) $data['qty']) . ' MT';
$subjek = "Offer request: {$data['product']}, {$jumlah} per month";
$badan = implode("\r\n", [
    'Product: ' . PRODUK[$data['product']] . " ({$data['product']})",
    "Quantity per month: {$jumlah}",
    "Destination: {$data['destination']}",
    "Name: {$data['name']}",
    'Company: ' . ($data['company'] !== '' ? $data['company'] : '-'),
    "Email: {$data['email']}",
    '',
    "IP: {$ip}",
    'Time: ' . gmdate('Y-m-d H:i:s') . ' UTC',
]);
$header = [
    'From' => 'GML website <' . DARI . '>',
    'Reply-To' => $data['email'],
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
];

if (!@mail(KE, $subjek, $badan, $header, '-f' . DARI)) {
    selesai(500, false, 'Your request was not sent because our mail server did not accept it. Please email ' . KE . '.');
}
selesai(200, true, $sukses);
