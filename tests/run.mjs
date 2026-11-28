// 三個外掛的整合測試：在拋棄式 WordPress（Docker）裡實際登入、送表單、看前台輸出。
// 執行：npm test（會自己起環境、測完收掉；加 KEEP=1 保留環境方便除錯）
import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const HERE = dirname(fileURLToPath(import.meta.url));
const COMPOSE = ['compose', '-f', join(HERE, 'docker-compose.yml')];
const PORT = process.env.FW_TEST_PORT || '8089';
const BASE = `http://127.0.0.1:${PORT}`;
const ADMIN = { user: 'admin', pass: 'Admin-Pass-2345!' };
const SUB = { user: 'subscriber1', pass: 'Sub-Pass-2345!', email: 'sub1@example.com' };
const LOCK = { user: 'locktest', pass: 'Lock-Pass-2345!' };
const FAKE_IP = '203.0.113.7';

const docker = (args, opts = {}) => execFileSync('docker', [...COMPOSE, ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], ...opts });
const wp = (...args) => docker(['exec', '-T', 'cli', 'wp', ...args]).trim();
const php = (code) => wp('eval', code);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

// 簡單的 cookie jar，每個「瀏覽器」一個
function browser() {
	const jar = new Map();
	async function req(path, { method = 'GET', form, headers = {} } = {}) {
		const h = { 'X-Forwarded-For': FAKE_IP, ...headers };
		if (jar.size) h.Cookie = [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
		let body;
		if (form) {
			body = new URLSearchParams(form).toString();
			h['Content-Type'] = 'application/x-www-form-urlencoded';
		}
		const res = await fetch(BASE + path, { method, headers: h, body, redirect: 'manual' });
		for (const c of res.headers.getSetCookie()) {
			const [pair] = c.split(';');
			const i = pair.indexOf('=');
			const k = pair.slice(0, i), v = pair.slice(i + 1);
			if (/expires=Thu, 01[- ]Jan[- ]1970/i.test(c) || v === 'deleted') jar.delete(k); else jar.set(k, v);
		}
		return { status: res.status, location: res.headers.get('location') || '', text: await res.text() };
	}
	async function login(user, pass) {
		await req('/wp-login.php');
		return req('/wp-login.php', { method: 'POST', form: { log: user, pwd: pass, 'wp-submit': 'Log In', testcookie: '1', redirect_to: BASE + '/wp-admin/' } });
	}
	const loggedIn = () => [...jar.keys()].some((k) => k.startsWith('wordpress_logged_in_'));
	return { req, login, loggedIn, jar };
}
const nonceFrom = (html, name = '_wpnonce') => (html.match(new RegExp(`name="${name}" value="([^"]+)"`)) || [])[1];

before(async () => {
	docker(['up', '-d'], { env: { ...process.env, FW_TEST_PORT: PORT } });
	for (let i = 0; i < 60; i++) {
		try { docker(['exec', '-T', 'cli', 'test', '-f', '/var/www/html/wp-config.php']); break; } catch { await sleep(1000); }
	}
	for (let i = 0; i < 60; i++) {
		try { wp('db', 'check', '--quiet'); break; } catch { await sleep(1000); }
	}
	try { wp('core', 'is-installed'); } catch {
		wp('core', 'install', `--url=${BASE}`, '--title=FW Test', `--admin_user=${ADMIN.user}`, `--admin_password=${ADMIN.pass}`, '--admin_email=admin@example.com', '--skip-email');
	}
	wp('rewrite', 'structure', '/%postname%/');
	wp('plugin', 'activate', 'fw-emergency-banner', 'fw-event-blocks', 'fw-login-hardening');
	for (const u of [SUB, LOCK]) {
		try { wp('user', 'get', u.user); } catch { wp('user', 'create', u.user, u.email || `${u.user}@example.com`, `--user_pass=${u.pass}`, '--role=subscriber'); }
	}
	for (let i = 0; i < 30; i++) {
		try { if ((await fetch(BASE + '/wp-login.php')).status === 200) break; } catch { /* 還沒起來 */ }
		await sleep(1000);
	}
});

after(() => {
	if (!process.env.KEEP) docker(['down', '-v']);
});

// ---------------- 緊急公告橫幅 ----------------

const setBanner = (obj) => wp('option', 'update', 'fw_emergency_banner', JSON.stringify(obj), '--format=json');
const now = () => Math.floor(Date.now() / 1000);

test('緊急公告：啟用後首頁最上方顯示，等級與連結正確', async () => {
	setBanner({ enabled: true, message: '颱風警報，今晚活動取消', level: 'danger', link: 'https://example.com/notice', start: '', end: '' });
	const { text } = await browser().req('/');
	assert.match(text, /class="fw-eb fw-eb--danger" role="region" aria-label="緊急公告"/);
	assert.match(text, /颱風警報，今晚活動取消/);
	assert.match(text, /href="https:\/\/example\.com\/notice"/);
	assert.equal((text.match(/class="fw-eb fw-eb--/g) || []).length, 1, '同一頁只能輸出一次');
	const bodyAt = text.indexOf('<body');
	assert.ok(text.indexOf('fw-eb fw-eb--') > bodyAt && text.indexOf('fw-eb fw-eb--') - bodyAt < 2000, '公告要緊接在 <body> 之後');
});

test('緊急公告：還沒到開始時間、已過結束時間、未啟用時都不顯示', async () => {
	const b = browser();
	setBanner({ enabled: true, message: '未來公告', level: 'info', link: '', start: String(now() + 3600), end: '' });
	assert.doesNotMatch((await b.req('/')).text, /未來公告/);
	setBanner({ enabled: true, message: '過期公告', level: 'info', link: '', start: '', end: String(now() - 60) });
	assert.doesNotMatch((await b.req('/')).text, /過期公告/);
	setBanner({ enabled: false, message: '停用公告', level: 'info', link: '', start: '', end: '' });
	assert.doesNotMatch((await b.req('/')).text, /停用公告/);
	setBanner({ enabled: true, message: '區間內公告', level: 'info', link: '', start: String(now() - 60), end: String(now() + 3600) });
	assert.match((await b.req('/')).text, /區間內公告/);
});

test('緊急公告：內容會跳脫，不能注入程式碼', async () => {
	setBanner({ enabled: true, message: '<script>alert(1)</script>"><img src=x onerror=alert(2)>', level: 'warning', link: 'javascript:alert(3)', start: '', end: '' });
	const { text } = await browser().req('/');
	assert.doesNotMatch(text, /<script>alert\(1\)<\/script>/);
	assert.doesNotMatch(text, /<img src=x onerror/);
	assert.doesNotMatch(text, /href="javascript:/);
	assert.match(text, /&lt;script&gt;alert\(1\)&lt;\/script&gt;/);
});

test('緊急公告：管理者用後台表單發布與下架；沒有 nonce 或權限不足會被擋', async () => {
	setBanner({ enabled: false, message: '', level: 'warning', link: '', start: '', end: '' });
	const admin = browser();
	await admin.login(ADMIN.user, ADMIN.pass);
	assert.ok(admin.loggedIn(), '管理者要登入成功');
	const page = await admin.req('/wp-admin/admin.php?page=fw-emergency-banner');
	assert.equal(page.status, 200);
	const nonce = nonceFrom(page.text);
	assert.ok(nonce);

	const noNonce = await admin.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_eb_save', 'fw_eb[enabled]': '1', 'fw_eb[message]': '沒有 nonce' } });
	assert.notEqual(noNonce.status, 302);
	assert.doesNotMatch((await browser().req('/')).text, /沒有 nonce/);

	const save = await admin.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_eb_save', _wpnonce: nonce, 'fw_eb[enabled]': '1', 'fw_eb[message]': '後台發布的公告', 'fw_eb[level]': 'warning', 'fw_eb[start]': '', 'fw_eb[end]': '' } });
	assert.equal(save.status, 302);
	assert.match(save.location, /updated=1/);
	assert.match((await browser().req('/')).text, /後台發布的公告/);

	const off = await admin.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_eb_save', _wpnonce: nonce, fw_eb_action: 'off' } });
	assert.equal(off.status, 302);
	assert.doesNotMatch((await browser().req('/')).text, /後台發布的公告/);

	const sub = browser();
	await sub.login(SUB.user, SUB.pass);
	const denied = await sub.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_eb_save', _wpnonce: nonce, 'fw_eb[enabled]': '1', 'fw_eb[message]': '訂閱者發布' } });
	assert.notEqual(denied.status, 302);
	assert.doesNotMatch((await browser().req('/')).text, /訂閱者發布/);
});

test('緊急公告：開始時間以網站時區解讀', () => {
	wp('option', 'update', 'timezone_string', 'Asia/Taipei');
	const ts = php('echo fw_eb_local_to_ts("2026-12-01T09:00");');
	assert.equal(ts, String(Date.UTC(2026, 11, 1, 1, 0) / 1000));
	assert.equal(php('echo fw_eb_ts_to_local(' + ts + ');'), '2026-12-01T09:00');
});

// ---------------- 活動資訊區塊 ----------------

test('活動區塊：對比計算與色票自動修正', () => {
	assert.equal(php('echo round(fw_evb_contrast("#000000","#ffffff"),2);'), '21');
	assert.equal(php('echo round(fw_evb_contrast("#777777","#ffffff"),2);'), '4.48');
	assert.equal(php('echo fw_evb_hex("#ABC");'), '#aabbcc');
	assert.equal(php('echo fw_evb_hex("red");'), '');
	const out = JSON.parse(php('echo json_encode(fw_evb_fix_palette(["primary"=>"#ffd60a","on_primary"=>"#ffffff","accent"=>"#ffd60a","surface"=>"#ffffff","text"=>"#cccccc"]));'));
	assert.equal(out[0].on_primary, '#000000', '黃底白字改黑字');
	assert.equal(out[0].text, '#000000', '白底淺灰字改黑字');
	assert.notEqual(out[0].accent, '#ffd60a', '白底黃色強調色要換掉');
	assert.deepEqual(out[1].sort(), ['accent', 'on_primary', 'text']);
	const ok = JSON.parse(php('echo json_encode(fw_evb_fix_palette(["primary"=>"#1d3557","on_primary"=>"#ffffff","accent"=>"#b00020","surface"=>"#ffffff","text"=>"#1a1a1a"]));'));
	assert.deepEqual(ok[1], [], '對比足夠的色票不改');
});

test('活動區塊：時刻表、資訊卡片、地圖在前台正確輸出並跳脫', async () => {
	const rows = '18:00|開幕表演|主舞台\\n19:30|<b>壓軸</b>|海灘舞台\\n\\n|';
	const content = [
		`<!-- wp:fw/schedule {"title":"第一天","rows":"${rows}"} /-->`,
		'<!-- wp:fw/info-card {"heading":"交通資訊","body":"接駁車每 20 分鐘一班","linkUrl":"https://example.com/bus","linkText":"接駁時刻"} /-->',
		'<!-- wp:fw/map {"title":"活動會場","address":"屏東縣恆春鎮"} /-->',
	].join('\n');
	const id = wp('post', 'create', '--post_type=page', '--post_status=publish', '--post_title=示範活動', `--post_content=${content}`, '--porcelain');
	const url = wp('post', 'url', id);
	const { status, text } = await browser().req(url.replace(BASE, ''));
	assert.equal(status, 200);
	assert.match(text, /<caption>第一天<\/caption>/);
	assert.match(text, /<th scope="col">時間<\/th><th scope="col">節目<\/th><th scope="col">地點<\/th>/);
	assert.match(text, /<td>18:00<\/td><td>開幕表演<\/td><td>主舞台<\/td>/);
	assert.match(text, /&lt;b&gt;壓軸&lt;\/b&gt;/);
	assert.equal((text.match(/<tr><td>/g) || []).length, 2, '空行與只有分隔符號的行要略過');
	assert.match(text, /<h3 class="fw-evb-card__heading">交通資訊<\/h3>/);
	assert.match(text, /<a href="https:\/\/example\.com\/bus">接駁時刻<\/a>/);
	assert.match(text, /<iframe src="https:\/\/www\.google\.com\/maps\?output=embed&#038;q=%E5%B1%8F%E6%9D%B1/);
	assert.match(text, /title="活動會場 地圖"/);
	assert.match(text, /--fw-evb-primary:#[0-9a-f]{6}/, '色票 CSS 變數要輸出');
});

test('活動區塊：沒有地點欄時不出現地點欄位；空的區塊不輸出', () => {
	const html = php('echo fw_evb_render_schedule(["title"=>"","rows"=>"10:00|報到"]);');
	assert.doesNotMatch(html, /地點/);
	assert.match(html, /<td>10:00<\/td><td>報到<\/td><\/tr>/);
	assert.equal(php('echo fw_evb_render_schedule(["rows"=>"\\n\\n"]);'), '');
	assert.equal(php('echo fw_evb_render_card([]);'), '');
	assert.equal(php('echo fw_evb_render_map(["address"=>"  "]);'), '');
});

test('活動區塊：後台色票表單儲存時自動修正並提示', async () => {
	const admin = browser();
	await admin.login(ADMIN.user, ADMIN.pass);
	const page = await admin.req('/wp-admin/options-general.php?page=fw-event-blocks');
	const nonce = nonceFrom(page.text);
	const res = await admin.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_evb_save', _wpnonce: nonce, 'fw_evb[primary]': '#ffd60a', 'fw_evb[on_primary]': '#ffffff', 'fw_evb[accent]': '#1d3557', 'fw_evb[surface]': '#ffffff', 'fw_evb[text]': '#1a1a1a' } });
	assert.equal(res.status, 302);
	assert.match(res.location, /fixed=on_primary/);
	const saved = JSON.parse(wp('option', 'get', 'fw_event_blocks_palette', '--format=json'));
	assert.equal(saved.on_primary, '#000000');
	const notice = await admin.req(res.location.replace(BASE, ''));
	assert.match(notice.text, /以下顏色對比不足，已自動調整：主色上的文字色/);
});

// ---------------- 登入安全強化 ----------------

const loginErrorOf = (html) => (html.match(/<div id="login_error"[^>]*>([\s\S]*?)<\/div>/) || [])[1] || '';

test('登入：帳號不存在與密碼錯誤顯示同一句話', async () => {
	php('fw_lh_clear("subscriber1"); fw_lh_clear("no-such-user-xyz");');
	const a = await browser().login(SUB.user, 'wrong-password');
	const b = await browser().login('no-such-user-xyz', 'wrong-password');
	const ea = loginErrorOf(a.text), eb = loginErrorOf(b.text);
	assert.match(ea, /帳號或密碼不正確/);
	assert.equal(ea.replace(/\s+/g, ' ').trim(), eb.replace(/\s+/g, ' ').trim());
	assert.doesNotMatch(a.text + b.text, /is not registered|The password you entered|incorrect/i);
});

test('登入：連續失敗 5 次後鎖定，密碼正確也進不去；解除後恢復', async () => {
	php('fw_lh_clear("locktest");');
	for (let i = 0; i < 5; i++) await browser().login(LOCK.user, 'wrong-' + i);
	assert.equal(php('echo fw_lh_is_locked("locktest") ? "1" : "0";'), '1');
	const b = browser();
	const res = await b.login(LOCK.user, LOCK.pass);
	assert.ok(!b.loggedIn(), '鎖定中不能登入');
	assert.match(loginErrorOf(res.text), /帳號或密碼不正確/);
	const left = Number(php('$s = fw_lh_state("locktest"); echo $s["locked_until"] - time();'));
	assert.ok(left > 14 * 60 && left <= 15 * 60, `鎖定約 15 分鐘（剩 ${left} 秒）`);
	php('fw_lh_clear("locktest");');
	const c = browser();
	await c.login(LOCK.user, LOCK.pass);
	assert.ok(c.loggedIn(), '解除後可登入');
});

test('登入：用 email 登入與用帳號登入共用同一個失敗計數', async () => {
	php('fw_lh_clear("locktest");');
	for (let i = 0; i < 3; i++) await browser().login('locktest@example.com', 'wrong-' + i);
	for (let i = 0; i < 2; i++) await browser().login(LOCK.user, 'wrong-' + i);
	assert.equal(php('echo fw_lh_is_locked("locktest") ? "1" : "0";'), '1');
	php('fw_lh_clear("locktest");');
});

test('登入：不存在的帳號同樣會被鎖定（不能從鎖定行為推測帳號是否存在）', async () => {
	php('fw_lh_clear("ghost-user");');
	for (let i = 0; i < 5; i++) await browser().login('ghost-user', 'x' + i);
	assert.equal(php('echo fw_lh_is_locked("ghost-user") ? "1" : "0";'), '1');
	php('fw_lh_clear("ghost-user");');
});

test('登入：成功登入會清除失敗計數', async () => {
	php('fw_lh_clear("locktest");');
	for (let i = 0; i < 4; i++) await browser().login(LOCK.user, 'wrong-' + i);
	const b = browser();
	await b.login(LOCK.user, LOCK.pass);
	assert.ok(b.loggedIn());
	assert.equal(php('echo count(fw_lh_state("locktest")["fails"]);'), '0');
});

test('登入紀錄：記下時間、帳號、來源 IP 與結果', async () => {
	wp('option', 'delete', 'fw_login_hardening_log');
	php('fw_lh_clear("locktest");');
	await browser().login(LOCK.user, 'wrong');
	const b = browser();
	await b.login(LOCK.user, LOCK.pass);
	const log = JSON.parse(wp('option', 'get', 'fw_login_hardening_log', '--format=json'));
	assert.equal(log[0].result, 'success');
	assert.equal(log[1].result, 'fail');
	assert.equal(log[0].ip, FAKE_IP);
	assert.equal(log[0].login, 'locktest');
	assert.ok(Math.abs(log[0].t - now()) < 60);
});

test('忘記密碼：輸入不存在的帳號，跟存在時一樣導到「請查看信箱」', async () => {
	const b = browser();
	await b.req('/wp-login.php?action=lostpassword');
	const res = await b.req('/wp-login.php?action=lostpassword', { method: 'POST', form: { user_login: 'definitely-not-a-user', 'wp-submit': 'Get New Password' } });
	assert.equal(res.status, 302);
	assert.match(res.location, /checkemail=confirm/);
});

test('密碼最短效期：剛改過密碼的使用者不能馬上再改；管理者設為 0 後可以', async () => {
	wp('option', 'update', 'fw_login_hardening', JSON.stringify({ max_fails: 5, window_min: 15, lock_min: 15, min_age_days: 1 }), '--format=json');
	const uid = wp('user', 'get', SUB.user, '--field=ID');
	php(`update_user_meta(${uid}, "fw_lh_pw_changed", time());`);
	assert.ok(Number(php(`echo fw_lh_min_age_remaining(${uid});`)) > 86000);

	php('fw_lh_clear("subscriber1");');
	const b = browser();
	await b.login(SUB.user, SUB.pass);
	assert.ok(b.loggedIn());
	const page = await b.req('/wp-admin/profile.php');
	const nonce = nonceFrom(page.text);
	const res = await b.req('/wp-admin/profile.php', {
		method: 'POST',
		form: { _wpnonce: nonce, from: 'profile', checkuser_id: uid, action: 'update', user_id: uid, email: SUB.email, nickname: SUB.user, pass1: 'New-Pass-9876!', pass2: 'New-Pass-9876!' },
	});
	assert.equal(res.status, 200, '有錯誤時停在原頁');
	assert.match(res.text, /密碼變更後需間隔一段時間才能再次變更/);
	const still = browser();
	await still.login(SUB.user, SUB.pass);
	assert.ok(still.loggedIn(), '舊密碼仍然有效');

	wp('option', 'update', 'fw_login_hardening', JSON.stringify({ max_fails: 5, window_min: 15, lock_min: 15, min_age_days: 0 }), '--format=json');
	assert.equal(php(`echo fw_lh_min_age_remaining(${uid});`), '0');
});

test('登入安全：設定值有上下限，鎖定時間不得低於 15 分鐘', async () => {
	const admin = browser();
	await admin.login(ADMIN.user, ADMIN.pass);
	const page = await admin.req('/wp-admin/users.php?page=fw-login-hardening');
	assert.equal(page.status, 200);
	const nonce = nonceFrom(page.text);
	const res = await admin.req('/wp-admin/admin-post.php', { method: 'POST', form: { action: 'fw_lh_save', _wpnonce: nonce, 'fw_lh[max_fails]': '1', 'fw_lh[window_min]': '0', 'fw_lh[lock_min]': '1', 'fw_lh[min_age_days]': '99' } });
	assert.equal(res.status, 302);
	const s = JSON.parse(wp('option', 'get', 'fw_login_hardening', '--format=json'));
	assert.deepEqual(s, { max_fails: 3, window_min: 1, lock_min: 15, min_age_days: 30 });
	wp('option', 'delete', 'fw_login_hardening');
});

test('三個外掛啟用時沒有 PHP 錯誤或警告', () => {
	const logs = docker(['logs', 'wordpress'], { stdio: ['ignore', 'pipe', 'pipe'] });
	assert.doesNotMatch(logs, /PHP (Fatal|Warning|Notice|Deprecated).*fw-/);
});
