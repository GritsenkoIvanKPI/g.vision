<?php
/* Заявки з сайту → Telegram. Ключі лежать на сервері у gvision-config.php (поруч із public_html), не в коді.
   Перевірка: /api/lead?check=1 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
ini_set('display_errors', '0');

$cfg = [];
foreach ([dirname(__DIR__, 2) . '/gvision-config.php', __DIR__ . '/config.php'] as $file) {
  if (@is_file($file)) { $cfg = require $file; break; }
}
$cfg = is_array($cfg) ? $cfg : [];
$token = trim((string)($cfg['telegram_bot_token'] ?? ''));
$chats = array_values(array_filter(array_map('trim', explode(',', (string)($cfg['telegram_chat_id'] ?? ''))), 'strlen'));
define('TG', ($cfg['telegram_api_base'] ?? 'https://api.telegram.org') . '/bot' . $token . '/');

const TITLES = ['contact' => '🔔 <b>Нова заявка</b>', 'cta' => '🔔 <b>Нова заявка</b>', 'wheel' => '🎁 <b>Нова заявка з колеса бонусів</b>'];
const FORMS = ['contact' => 'Контакти внизу сторінки', 'cta' => 'Блок «Побачте свій сайт до оплати»', 'wheel' => 'Колесо бонусів'];
const QUESTIONS = ['type' => 'Що потрібно', 'business' => 'Бізнес', 'when' => 'Коли'];

function reply(int $code, array $data): never {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
function clean($v, int $max = 200): string {
  $s = is_string($v) || is_int($v) || is_float($v) ? (string)$v : '';
  return mb_substr(trim((string)preg_replace('/[\x00-\x1f]+/', ' ', $s)), 0, $max, 'UTF-8');
}
function esc(string $v): string { return htmlspecialchars($v, ENT_NOQUOTES, 'UTF-8'); }

function limited(string $key, int $max, int $window = 600): bool {
  $fh = @fopen(sys_get_temp_dir() . '/gvision-lead-' . md5(__DIR__ . $key), 'c+');
  if (!$fh) return false;
  flock($fh, LOCK_EX);
  $now = time();
  $hits = array_filter(json_decode((string)stream_get_contents($fh), true) ?: [], fn($t) => $now - $t < $window);
  $over = count($hits) >= $max;
  if (!$over) $hits[] = $now;
  ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode(array_values($hits)));
  fclose($fh);
  return $over;
}

function tg(string $method, array $params): array {
  for ($try = 0; $try < 2; $try++) {
    $ch = curl_init(TG . $method);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode((object)$params, JSON_UNESCAPED_UNICODE),
      CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6]);
    $raw = curl_exec($ch);
    $r = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($r)) return $r;
  }
  return ['ok' => false, 'description' => 'unreachable: ' . curl_error($ch)];
}

function deliver($chat, array $msg, ?array $buttons): int {
  $send = fn($to, $b) => tg('sendMessage', $msg + ['chat_id' => $to] + ($b ? ['reply_markup' => ['inline_keyboard' => $b]] : []));
  $r = $send($chat, $buttons);
  $moved = $r['parameters']['migrate_to_chat_id'] ?? null;
  if (empty($r['ok']) && $moved) {
    error_log("G.Vision lead: chat $chat became a supergroup, put the new id into gvision-config.php: $moved");
    $chat = $moved;
    $r = $send($chat, $buttons);
  }
  // заявка важливіша за кнопки: якщо Telegram їх не прийняв, шлемо без них
  if (empty($r['ok']) && $buttons && preg_match('/button|url/i', $r['description'] ?? '')) $r = $send($chat, null);
  if (empty($r['ok'])) error_log('G.Vision lead: Telegram refused: ' . ($r['description'] ?? 'no answer'));
  return empty($r['ok']) ? 0 : (int)($r['result']['message_id'] ?? 0);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$check = $method === 'GET' && ($_GET['check'] ?? '') === '1';
if ($method !== 'POST' && !$check) reply(405, ['ok' => false, 'error' => 'method_not_allowed']);

$addr = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$client = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')[0]) ?: $addr;
$kind = $check ? 'check ' : '';
if (limited($kind . $client, 10) || limited($kind . 'addr ' . $addr, 100)) reply(429, ['ok' => false, 'error' => 'too_many_requests']);

if ($check) {
  $valid = $token !== '' && !empty(tg('getMe', [])['ok']);
  $reach = $valid ? count(array_filter($chats, fn($c) => !empty(tg('getChat', ['chat_id' => $c])['ok']))) : 0;
  reply(200, ['token_present' => $token !== '', 'chat_id_present' => count($chats) > 0, 'token_valid' => $valid,
    'chats_reachable' => $reach . '/' . count($chats), 'ready' => $reach > 0 && $reach === count($chats)]);
}

if ($token === '' || !$chats) {
  error_log('G.Vision lead: no token or chat id in gvision-config.php');
  reply(500, ['ok' => false, 'error' => 'not_configured']);
}

$body = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
if (!is_array($body)) $body = [];
if (clean($body['website'] ?? '') !== '') reply(200, ['ok' => true]); // приховане поле заповнюють лише боти

$phone = clean($body['phone'] ?? '', 40);
$digits = (string)preg_replace('/\D/', '', $phone);
if (!preg_match('/^[+\d\s()-]+$/D', $phone) || strlen($digits) < 9 || strlen($digits) > 15) reply(400, ['ok' => false, 'error' => 'bad_phone']);

$intl = strlen($digits) === 10 && $digits[0] === '0' ? '38' . $digits : (strlen($digits) === 9 ? '380' . $digits : $digits);
$source = is_string($body['source'] ?? null) && isset(FORMS[$body['source']]) ? $body['source'] : 'contact';
$tel = '<b>Телефон:</b> +' . $intl;
$msg = ['parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
$quiz = ($body['stage'] ?? '') === 'quiz';

if ($quiz) {
  $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
  $rows = [];
  foreach (QUESTIONS as $k => $q) if (($a = clean($answers[$k] ?? '')) !== '') $rows[] = "<b>$q:</b> " . esc($a);
  if (!$rows) reply(400, ['ok' => false, 'error' => 'no_answers']);
  $lines = ['📝 <b>Відповіді клієнта</b>', '', $tel, ...$rows];
  $to = $body['reply_to'] ?? null;
  if (count($chats) === 1 && is_int($to) && $to > 0) $msg['reply_parameters'] = ['message_id' => $to, 'allow_sending_without_reply' => true];
} else {
  $bonus = $source === 'wheel' ? clean($body['bonus'] ?? '', 80) : '';
  $type = clean($body['type'] ?? '', 80);
  $page = clean($body['page'] ?? '', 400);
  $when = (new DateTime('now', new DateTimeZone('Europe/Kyiv')))->format('d.m.Y, H:i');
  $lines = [TITLES[$source], '', $tel];
  if ($bonus !== '') $lines[] = '<b>Бонус:</b> ' . esc($bonus);
  if ($type !== '') $lines[] = '<b>Що потрібно:</b> ' . esc($type);
  array_push($lines, '', '<i>Форма:</i> ' . FORMS[$source], "<i>Коли:</i> $when (Київ)");
  if ($page !== '') $lines[] = '<i>Сторінка:</i> ' . esc($page);
}
$msg['text'] = implode("\n", $lines);

$buttons = $quiz || strlen($intl) < 11 ? null
  : [[['text' => 'Написати в Telegram', 'url' => "https://t.me/+$intl"], ['text' => 'WhatsApp', 'url' => "https://wa.me/$intl"]]];
$id = 0;
foreach ($chats as $chat) $id = deliver($chat, $msg, $buttons) ?: $id;
$id ? reply(200, ['ok' => true, 'id' => $id]) : reply(502, ['ok' => false, 'error' => 'delivery_failed']);
