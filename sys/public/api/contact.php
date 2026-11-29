<?php
declare(strict_types=1);

// ============================================================
//  お問い合わせフォームの受付（さくらのレンタルサーバー / PHP 8）
// ============================================================
//
// InquiryForm.tsx から JSON で POST された内容をサーバー側でも検証し、
// メールで送ります。データベースやファイルへの保存はしません。
//
// ■ 受信するメールアドレスは、このファイルには書きません。サーバーの
//   ホームディレクトリ（公開フォルダ ~/www/ の外）に置く設定ファイル
//   ~/hannari-contact-config.php から読みます。書き方は
//   sys/contact-config.example.php を参照してください。
//   ファイルがないと送信せず、フォームには「送信できませんでした」と表示されます。
// ■ FROM_ADDRESS は、このサーバーで送信できるドメインのアドレスにしてください
//   （別ドメインにすると迷惑メール扱いされやすくなります）。
// ■ npm run dev では PHP は動きません。
//
// 受け付ける JSON:
//   { "name": string, "email": string, "company": string,
//     "topic": "software" | "consulting" | "other", "message": string,
//     "website": string（ボット対策の見えない欄。人の送信では空） }

// このファイル（~/www/<ドメイン>/api/contact.php）から 3 つ上がホームディレクトリ。
const CONFIG_FILE_NAME = 'hannari-contact-config.php';
const FROM_ADDRESS = 'noreply@hannari.dev'; // 送信元アドレス
const FROM_NAME = 'はんなりdev お問い合わせフォーム';
const SUBJECT_PREFIX = '[はんなりdev] ';
const ALLOWED_ORIGINS = ['https://hannari.dev', 'https://www.hannari.dev'];
const RATE_LIMIT_SECONDS = 60;              // 同じ IP から続けて送れない秒数
const MAX_BODY_BYTES = 32768;
// Cloudflare の公開 IP 範囲（2026-11-29 取得）。変わった場合は更新します。
// https://www.cloudflare.com/ips-v4  https://www.cloudflare.com/ips-v6
const CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
    '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
    '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
    '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
];

const TOPIC_LABELS = [
    'software' => 'Web／クラウド／アプリ開発',
    'consulting' => 'ITコンサルティング',
    'other' => 'その他',
];

date_default_timezone_set('Asia/Tokyo');
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** 文字列の項目を取り出して前後の空白を除く。文字列でなければ空文字。 */
function field(array $data, string $key): string
{
    $v = $data[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

/** IP アドレスが CIDR 形式の範囲（IPv4 / IPv6）に含まれるか。 */
function ipInRange(string $ip, string $cidr): bool
{
    [$base, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip);
    $b = @inet_pton($base);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bytes = intdiv((int) $bits, 8);
    $rest = (int) $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/**
 * 訪問者の IP。接続元が Cloudflare の場合だけ CF-Connecting-IP を使う。
 * それ以外から届いたヘッダーは誰でも偽れるため、使わない。
 */
function clientIp(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $forwarded = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if (filter_var($forwarded, FILTER_VALIDATE_IP) === false) return $remote;
    foreach (CLOUDFLARE_RANGES as $range) {
        if (ipInRange($remote, $range)) return $forwarded;
    }
    return $remote;
}

// --- リクエストの形式 ------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

// 別サイトのページからの送信は受け付けない（Origin が付いている場合のみ確認）。
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && !in_array($origin, ALLOWED_ORIGINS, true)) {
    respond(403, ['ok' => false, 'error' => 'forbidden_origin']);
}

// JSON 以外は受け付けない（ブラウザーでは別サイトからの送信に事前確認が必要になる）。
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    respond(415, ['ok' => false, 'error' => 'unsupported_media_type']);
}

$configFile = dirname(__DIR__, 3) . '/' . CONFIG_FILE_NAME;
$config = is_file($configFile) ? require $configFile : null;
$toAddress = is_array($config) && is_string($config['to'] ?? null) ? trim($config['to']) : '';
if (filter_var($toAddress, FILTER_VALIDATE_EMAIL) === false) {
    respond(503, ['ok' => false, 'error' => 'not_configured']);
}

$raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
if ($raw === false || strlen($raw) > MAX_BODY_BYTES) {
    respond(413, ['ok' => false, 'error' => 'too_large']);
}
if (!mb_check_encoding($raw, 'UTF-8')) {
    respond(400, ['ok' => false, 'error' => 'bad_encoding']);
}
$data = json_decode($raw, true);
if (!is_array($data)) {
    respond(400, ['ok' => false, 'error' => 'bad_json']);
}

// --- ボット対策（見えない欄に入力があれば、送ったふりをして破棄） ----------

if (field($data, 'website') !== '') {
    respond(200, ['ok' => true]);
}

// --- 入力内容の検証（フォーム側と同じ条件） --------------------------------

$name = field($data, 'name');
$email = field($data, 'email');
$company = field($data, 'company');
$topic = field($data, 'topic');
$message = field($data, 'message');

$errors = [];
if ($name === '' || mb_strlen($name) > 100) $errors[] = 'name';
if ($email === '' || mb_strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) $errors[] = 'email';
if (mb_strlen($company) > 200) $errors[] = 'company';
if (!array_key_exists($topic, TOPIC_LABELS)) $errors[] = 'topic';
if ($message === '' || mb_strlen($message) > 4000) $errors[] = 'message';
if ($errors) {
    respond(422, ['ok' => false, 'error' => 'invalid', 'fields' => $errors]);
}

// 件名やヘッダーに入る値から改行などの制御文字を除く（ヘッダー差し込み対策）。
$stripControls = static fn(string $s): string => preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s) ?? '';
$name = $stripControls($name);
$company = $stripControls($company);
// メールアドレスは FILTER_VALIDATE_EMAIL で改行を含まないことを確認済み。

// --- 連続送信の制限 ----------------------------------------------------------

$ip = clientIp();
$stamp = sys_get_temp_dir() . '/hannari-contact-' . hash('sha256', $ip . '|' . __FILE__);
if (is_file($stamp) && time() - (int) filemtime($stamp) < RATE_LIMIT_SECONDS) {
    header('Retry-After: ' . RATE_LIMIT_SECONDS);
    respond(429, ['ok' => false, 'error' => 'too_many_requests']);
}
@touch($stamp);

// --- メール送信 --------------------------------------------------------------

mb_language('uni');
mb_internal_encoding('UTF-8');

$topicLabel = TOPIC_LABELS[$topic];
$subject = SUBJECT_PREFIX . $topicLabel . '（' . $name . ' 様）';
$body = implode("\n", [
    'はんなりdev のお問い合わせフォームから送信がありました。',
    'このメールに返信すると、送信者のアドレスへ届きます。',
    '',
    'お名前: ' . $name,
    'メールアドレス: ' . $email,
    '会社名・団体名: ' . ($company !== '' ? $company : '（未入力）'),
    'ご相談の種類: ' . $topicLabel,
    '',
    '--- お問い合わせ内容 ---',
    $message,
    '------------------------',
    '',
    '送信日時: ' . date('Y-m-d H:i:s'),
]);
$headers = implode("\r\n", [
    'From: ' . mb_encode_mimeheader(FROM_NAME) . ' <' . FROM_ADDRESS . '>',
    'Reply-To: ' . $email,
]);

if (!mb_send_mail($toAddress, $subject, $body, $headers, '-f' . FROM_ADDRESS)) {
    @unlink($stamp); // 送れなかった場合は、すぐに再送できるようにする
    respond(500, ['ok' => false, 'error' => 'send_failed']);
}

respond(200, ['ok' => true]);
