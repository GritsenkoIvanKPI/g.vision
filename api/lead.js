/* ============================================================================
   G.Vision: заявки з сайту → Telegram   (Vercel serverless function: /api/lead)
   ============================================================================
   Та сама схема, що на UGP, Amber Key і Vektrum.

   НАЛАШТУВАННЯ: Vercel → Project → Settings → Environment Variables (НЕ в коді, репозиторій публічний):
     TELEGRAM_BOT_TOKEN   токен бота від @BotFather
     TELEGRAM_CHAT_ID     куди писати: група = від'ємне число (-100…), особистий чат = додатне;
                          кілька чатів через кому
   Після додавання: Deployments → Redeploy, інакше змінні не підхопляться.

   Перевірка: /api/lead?check=1 має показати "ready": true (нічого не надсилає, ключів не показує)
   ============================================================================ */

const API = process.env.TELEGRAM_API_BASE || 'https://api.telegram.org'; // інша адреса лише для локальних тестів

const esc = v => String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
// обрізаємо все, що прийшло з браузера
const clean = (v, max = 200) => (typeof v === 'string' || typeof v === 'number' ? String(v) : '').replace(/[\u0000-\u001f]+/g, ' ').trim().slice(0, max);

/* Захист від потоку заявок з однієї адреси. Живе в пам'яті інстансу: зупиняє флуд, але не є строгою гарантією.
   Ліміт 10, бо один відвідувач може чесно надіслати 4: форма, контакти, відповіді, бонус. */
const HITS = new Map();
function rateLimited(ip, max = 10, windowMs = 10 * 60 * 1000) {
  const now = Date.now();
  const recent = (HITS.get(ip) || []).filter(t => now - t < windowMs);
  const over = recent.length >= max;
  if (!over) recent.push(now);
  if (HITS.size > 5000) HITS.clear();
  HITS.set(ip, recent);
  return over;
}

async function tg(method, params) {
  const call = () => fetch(`${API}/bot${process.env.TELEGRAM_BOT_TOKEN}/${method}`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(params),
    signal: AbortSignal.timeout(4000),
  }).then(r => r.json());
  try { return await call(); } catch { /* мережа моргнула: ще одна спроба */ }
  try { return await call(); } catch (e) { return { ok: false, description: 'unreachable: ' + e.name }; }
}

async function deliver(chat, msg, markup) {
  const send = (chat_id, m) => tg('sendMessage', { ...msg, chat_id, ...(m ? { reply_markup: { inline_keyboard: m } } : {}) });
  let r = await send(chat, markup);
  // група стала супергрупою й змінила id: доставляємо за новим
  const moved = r.parameters && r.parameters.migrate_to_chat_id;
  if (!r.ok && moved) {
    console.error('TELEGRAM_CHAT_ID змінився: група стала супергрупою, онови змінну у Vercel на', moved);
    chat = moved; r = await send(chat, markup);
  }
  // Telegram відхиляє деякі посилання в кнопках, а заявка важливіша за кнопку
  if (!r.ok && markup && /button|url/i.test(r.description || '')) r = await send(chat, null);
  if (!r.ok) console.error('Telegram відмовив:', r.description);
  return r.ok ? r.result.message_id : 0;
}

const TITLES = {
  contact: '🔔 <b>Нова заявка</b>',
  cta: '🔔 <b>Нова заявка</b>',
  wheel: '🎁 <b>Нова заявка з колеса бонусів</b>',
};
const FORMS = { contact: 'Контакти внизу сторінки', cta: 'Блок «Побачте свій сайт до оплати»', wheel: 'Колесо бонусів' };
const QUESTIONS = { type: 'Що потрібно', business: 'Бізнес', when: 'Коли' };

module.exports = async (req, res) => {
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.setHeader('Cache-Control', 'no-store');

  const isCheck = req.method === 'GET' && /[?&]check=1\b/.test(req.url || '');
  if (req.method !== 'POST' && !isCheck) return res.status(405).json({ ok: false, error: 'method_not_allowed' });

  const ip = String(req.headers['x-forwarded-for'] || '').split(',')[0].trim() || (req.socket && req.socket.remoteAddress) || 'unknown';
  if (rateLimited((isCheck ? 'check ' : '') + ip)) return res.status(429).json({ ok: false, error: 'too_many_requests' });

  const token = process.env.TELEGRAM_BOT_TOKEN;
  const chats = String(process.env.TELEGRAM_CHAT_ID || '').split(',').map(s => s.trim()).filter(Boolean);

  if (isCheck) {
    const tokenOk = !!token && (await tg('getMe', {})).ok === true;
    const reach = tokenOk ? await Promise.all(chats.map(async c => (await tg('getChat', { chat_id: c })).ok === true)) : [];
    return res.status(200).json({
      token_present: !!token, chat_id_present: chats.length > 0, token_valid: tokenOk,
      chats_reachable: `${reach.filter(Boolean).length}/${chats.length}`, ready: reach.length > 0 && reach.every(Boolean),
    });
  }

  if (!token || !chats.length) {
    console.error('Не задані TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_ID');
    return res.status(500).json({ ok: false, error: 'not_configured' });
  }

  let body = req.body;
  if (typeof body === 'string') { try { body = JSON.parse(body); } catch { body = {}; } }
  if (!body || typeof body !== 'object') body = {};

  // пастка для ботів: поле приховане від людей. Відповідаємо «ок», щоб бот не підбирав далі
  if (clean(body.website)) return res.status(200).json({ ok: true });

  const phone = clean(body.phone, 40), digits = phone.replace(/\D/g, '');
  if (!/^[+\d\s()-]+$/.test(phone) || digits.length < 9 || digits.length > 15) return res.status(400).json({ ok: false, error: 'bad_phone' });

  // 0951234567 і 951234567 → 380951234567
  const intl = digits.length === 10 && digits[0] === '0' ? '38' + digits : digits.length === 9 ? '380' + digits : digits;
  const source = Object.hasOwn(FORMS, body.source) ? body.source : 'contact';
  const when = new Intl.DateTimeFormat('uk-UA', { timeZone: 'Europe/Kyiv', dateStyle: 'short', timeStyle: 'short' }).format(new Date());
  const tel = `<b>Телефон:</b> +${intl}`;
  const msg = { parse_mode: 'HTML', link_preview_options: { is_disabled: true } };

  if (body.stage === 'quiz') {
    // друге повідомлення: відповіді на необов'язкові питання, відповіддю на саму заявку
    const a = body.answers && typeof body.answers === 'object' ? body.answers : {};
    const rows = Object.entries(QUESTIONS).filter(([k]) => clean(a[k])).map(([k, q]) => `<b>${q}:</b> ${esc(clean(a[k]))}`);
    if (!rows.length) return res.status(400).json({ ok: false, error: 'no_answers' });
    msg.text = ['📝 <b>Відповіді клієнта</b>', '', tel, ...rows].join('\n');
    if (chats.length === 1 && Number.isSafeInteger(body.reply_to) && body.reply_to > 0) {
      msg.reply_parameters = { message_id: body.reply_to, allow_sending_without_reply: true };
    }
  } else {
    const bonus = source === 'wheel' && clean(body.bonus, 80), type = clean(body.type, 80), page = clean(body.page, 400);
    msg.text = [
      TITLES[source], '', tel,
      bonus ? `<b>Бонус:</b> ${esc(bonus)}` : null,
      type ? `<b>Що потрібно:</b> ${esc(type)}` : null,
      '', `<i>Форма:</i> ${FORMS[source]}`, `<i>Коли:</i> ${when} (Київ)`,
      page ? `<i>Сторінка:</i> ${esc(page)}` : null,
    ].filter(l => l !== null).join('\n');
  }

  const buttons = body.stage === 'quiz' || intl.length < 11 ? null
    : [[{ text: 'Написати в Telegram', url: `https://t.me/+${intl}` }, { text: 'WhatsApp', url: `https://wa.me/${intl}` }]];
  const ids = await Promise.all(chats.map(c => deliver(c, msg, buttons)));
  const id = ids.find(Boolean);
  // «Дякуємо» на сайті лише тоді, коли Telegram підтвердив доставку
  return id ? res.status(200).json({ ok: true, id }) : res.status(502).json({ ok: false, error: 'delivery_failed' });
};
