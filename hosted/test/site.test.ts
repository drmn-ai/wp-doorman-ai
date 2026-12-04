import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { testApp, freshDb, fakeGet } from './helpers.ts';
import { crawl, readPage, SiteKnowledge, sitemapUrls } from '../src/core/knowledge.ts';

const HOME = `<!doctype html><html lang="en"><head><title>Lena&#39;s Matches | Matchmaking</title>
<meta name="description" content="Matchmaking in the Bay Area"><script>var x = 1;</script></head>
<body><nav>Home Services Contact</nav><h1>Find your match</h1><p>Personal matchmaking &amp; dating coaching.</p>
<style>.a{}</style><nav>Home Services Contact</nav></body></html>`;
const SERVICES = '<html><head><title>Services</title></head><body><h2>Matchmaking packages</h2><p>Our VIP matchmaking package includes coaching sessions.</p></body></html>';

const PAGES = {
	'https://www.example.test/sitemap.xml': '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://www.example.test/pages-sitemap.xml</loc></sitemap><sitemap><loc>https://evil.test/x.xml</loc></sitemap></sitemapindex>',
	'https://www.example.test/pages-sitemap.xml': '<urlset><url><loc>https://www.example.test</loc></url><url><loc>https://www.example.test/services</loc></url><url><loc>https://elsewhere.test/page</loc></url></urlset>',
	'https://www.example.test': HOME,
	'https://www.example.test/services': SERVICES,
};

test('readPage keeps the text people see, once', () => {
	const page = readPage(HOME);
	assert.equal(page.title, "Lena's Matches | Matchmaking");
	assert.equal(page.description, 'Matchmaking in the Bay Area');
	assert.equal(page.lang, 'en');
	assert.ok(page.body.includes('Personal matchmaking & dating coaching.'));
	assert.ok(!page.body.includes('var x'));
	assert.equal(page.body.split('Home Services Contact').length, 2);
});

test('the sitemap gives the site own pages only', async () => {
	const urls = await sitemapUrls('https://www.example.test/', fakeGet(PAGES));
	assert.deepEqual(urls, ['https://www.example.test', 'https://www.example.test/services']);
});

test('a crawl stores pages, and search finds the best one', async () => {
	const { db } = await freshDb();
	const result = await crawl(db, 'lenas-matches', 'https://www.example.test/', fakeGet(PAGES));
	assert.equal(result.pages, 2);
	const knowledge = new SiteKnowledge(db, 'lenas-matches', "Lena's Matches", 'https://www.example.test');
	const hits = await knowledge.search('What is in the VIP package?');
	assert.equal(hits[0].url, 'https://www.example.test/services');
	assert.match(await knowledge.overview(), /Tagline: Matchmaking in the Bay Area/);
});

test('the widget endpoints answer only the site pages', async () => {
	const { app } = await testApp();
	const send = (origin: string | null) => app.fetch(new Request('https://agent.example.test/v1/chat', {
		method: 'POST',
		headers: { Host: 'agent.example.test', 'Content-Type': 'application/json', ...(origin ? { Origin: origin } : {}) },
		body: JSON.stringify({ messages: [{ role: 'user', content: 'Hi' }] }),
	}));
	const ok = await send('https://www.example.test');
	assert.equal(ok.status, 200);
	assert.equal(ok.headers.get('access-control-allow-origin'), 'https://www.example.test');
	assert.equal(((await ok.json()) as any).reply, 'Here is what the site says.');
	assert.equal((await send('https://evil.test')).status, 403);
	assert.equal((await send(null)).status, 403);

	const preflight = await app.fetch(new Request('https://agent.example.test/v1/chat', { method: 'OPTIONS', headers: { Host: 'agent.example.test', Origin: 'https://www.example.test' } }));
	assert.equal(preflight.status, 204);

	const voice = await app.fetch(new Request('https://agent.example.test/v1/voice/session', { method: 'POST', headers: { Host: 'agent.example.test', Origin: 'https://www.example.test' }, body: '{}' }));
	const session = (await voice.json()) as any;
	assert.equal(session.token, 'ephemeral-token');
	assert.equal(session.url, 'wss://api.x.ai/v1/realtime?model=grok-voice-latest');
	assert.equal(session.session.tools[0].name, 'search_site');
});

test('embed.js configures the widget and loads it from the agent host', async () => {
	const { app } = await testApp();
	const res = await app.fetch(new Request('https://agent.example.test/embed.js', { headers: { Host: 'agent.example.test' } }));
	const script = await res.text();
	assert.match(res.headers.get('content-type') ?? '', /javascript/);
	assert.ok(script.includes('"rest":"https://agent.example.test/v1/"'));
	assert.ok(script.includes('https://agent.example.test/assets/widget.js'));
});

test('the served widget is the plugin widget', () => {
	for (const file of ['widget.js', 'mic-worklet.js']) {
		assert.equal(readFileSync(new URL(`../public/assets/${file}`, import.meta.url), 'utf8'), readFileSync(new URL(`../../assets/${file}`, import.meta.url), 'utf8'), `${file} differs; run npm run sync-assets`);
	}
});
