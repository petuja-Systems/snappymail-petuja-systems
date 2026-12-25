import { test, expect } from './authenticated-ui-fixture.mjs';

const origin = 'http://127.0.0.1:8791',
	link = 'mailto:demo@example.com?subject=Test-E-Mail%20%E2%80%93%20Funktionspr%C3%BCfung&body=Hallo%20zusammen%2C%0D%0A%0D%0A'
		+ 'dies%20ist%20eine%20Demo-E-Mail%20zur%20%C3%9Cberpr%C3%BCfung%20der%20E-Mail-Integration.%0D%0A%0D%0AViele%20Gr%C3%BC%C3%9Fe%0D%0ARobin',
	message = {
		to: ['demo@example.com'],
		subject: 'Test-E-Mail – Funktionsprüfung',
		body: 'Hallo zusammen,\n\ndies ist eine Demo-E-Mail zur Überprüfung der E-Mail-Integration.\n\nViele Grüße\nRobin'
	},
	currentUrl = uri => '/#mailto=' + encodeURIComponent(uri),
	formerUrl = uri => '/?mailto&to=' + encodeURIComponent(uri),
	composer = page => page.locator('#V-PopupsCompose'),
	question = page => page.locator('#V-PopupsAsk');

async function expectMessage(page, { to = [], cc = [], bcc = [], subject = '', body = '' }) {
	await expect(composer(page)).toBeVisible();
	await expect.poll(() => composer(page).evaluate(dialog => {
		const addresses = name => {
				const list = dialog.querySelector('.emailaddresses:has(input[aria-labelledby="compose-' + name + '-label"])');
				return list.getClientRects().length ? [...list.querySelectorAll('li[title]')].map(item => item.title) : [];
			},
			plain = dialog.querySelector('.squire-plain'), html = dialog.querySelector('.squire-wysiwyg');
		return {
			to: addresses('to'), cc: addresses('cc'), bcc: addresses('bcc'),
			subject: dialog.querySelector('input[name="subject"]').value,
			body: (plain.getClientRects().length ? plain.value : html.innerText).replace(/\u00a0/g, ' ').replace(/\n$/, '')
		};
	})).toEqual({ to, cc, bcc, subject, body });
}

const expectNoWaitingLink = page => expect.poll(() => page.evaluate(() => sessionStorage.getItem('mailto'))).toBeNull();

async function expectNoComposer(page) {
	await expectNoWaitingLink(page);
	await expect(composer(page).and(page.locator('[open]'))).toHaveCount(0);
}

async function mailboxLoaded({ page, actions }, count) {
	await expect.poll(() => actions.filter(action => 'AccountsAndIdentities' === action).length).toBe(count);
	await expect(page.locator('#V-MailMessageList')).toBeVisible();
	// Time in which a link would open
	await page.waitForTimeout(500);
}

async function signIn(page) {
	await page.locator('#login-email').fill('demo@example.test');
	await page.locator('#login-password').fill('synthetic-password');
	await page.locator('#V-Login button[type=submit]').click();
	await expect(page.locator('#V-MailMessageList')).toBeVisible();
}

const openInApplication = (page, uri) => page.evaluate(hash => { location.hash = hash; }, currentUrl(uri).slice(1));

test.beforeEach(({ page }) => {
	page.on('dialog', dialog => dialog.accept());
});

test.afterEach(({ authenticated }) => {
	expect(authenticated.actions).not.toContain('SaveMessage');
	expect(authenticated.actions).not.toContain('SendMessage');
});

for (const [name, url] of [['current', currentUrl], ['former', formerUrl]]) {
	test(`${name} mailto registration opens the complete message once`, async ({ authenticated }) => {
		const { page } = authenticated;
		await authenticated.open({ url: url(link) });
		await expectMessage(page, message);
		expect(page.url()).toBe(origin + '/');
		await page.reload();
		await mailboxLoaded(authenticated, 2);
		await expectNoComposer(page);
	});

	test(`${name} mailto registration waits for the sign-in`, async ({ authenticated }) => {
		const { page } = authenticated;
		await authenticated.open({ url: url(link), signedIn: false });
		expect(page.url()).toBe(origin + '/');
		await expect(composer(page)).toHaveCount(0);
		await page.reload();
		await signIn(page);
		await expectMessage(page, message);
		await page.reload();
		await mailboxLoaded(authenticated, 2);
		await expectNoComposer(page);
	});
}

for (const editorDefaultType of ['Html', 'Plain']) {
	test(`mailto fields reach the ${editorDefaultType} composer as plain text with visible BCC`, async ({ authenticated }) => {
		const { page } = authenticated,
			markup = '<img src=x onerror="window.mailtoExecuted=1">',
			body = markup + '\n> <b>quote</b> &amp;\n\n  https://example.com/?ref=a&utm_source=b  c\n~~~blockquote~~~';
		await authenticated.open({ editorDefaultType, url: currentUrl('mailto:' + encodeURIComponent('"' + markup.replaceAll('"', '') + '" <a+b@example.com>')
			+ '?CC=c@example.com&cc=d@example.com&Bcc=e@example.com&attach=/etc/passwd&from=f@example.com&Subject='
			+ encodeURIComponent(markup) + '&body=' + encodeURIComponent(body)) });
		await expectMessage(page, {
			to: ['a+b@example.com'],
			cc: ['c@example.com', 'd@example.com'], bcc: ['e@example.com'], subject: markup, body
		});
		await expect(composer(page).locator('img, .squire-wysiwyg b, blockquote, details')).toHaveCount(0);
		expect(await page.evaluate(() => window.mailtoExecuted)).toBeUndefined();
	});
}

test('a mailto link waits for slowly loading identities', async ({ authenticated }) => {
	await authenticated.open({ url: currentUrl(link), identitiesDelay: 2000 });
	await expect(composer(authenticated.page)).toHaveCount(0);
	await expectMessage(authenticated.page, message);
});

test('a waiting mailto link is dropped on sign-out and after half an hour', async ({ authenticated }) => {
	const { page } = authenticated, waiting = () => page.evaluate(() => sessionStorage.getItem('mailto'));
	await authenticated.open({ url: currentUrl(link), identitiesDelay: 3000 });
	expect(await waiting()).toContain('demo@example.com');
	await page.evaluate(() => window.rl.app.logout());
	await expect(page.locator('#login-email')).toBeVisible();
	expect(await waiting()).toBeNull();

	for (const [age, opens] of [[31, false], [29, true]]) {
		await page.goto(origin + formerUrl(link));
		await expect(page.locator('#login-email')).toBeVisible();
		await page.evaluate(minutes => {
			const [time, uri] = JSON.parse(sessionStorage.getItem('mailto'));
			sessionStorage.setItem('mailto', JSON.stringify([time - minutes * 60000, uri]));
		}, age);
		await signIn(page);
		if (opens) {
			await expectMessage(page, message);
		} else {
			await expect.poll(waiting).toBeNull();
			await expectNoComposer(page);
			await page.evaluate(() => window.rl.app.logout());
			await expect(page.locator('#login-email')).toBeVisible();
		}
	}
});

test('a mailto link never replaces or extends an open or minimized message without a yes', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open();
	await page.evaluate(() => window.hasher.setHash('mailbox/INBOX'));
	const route = page.url();
	await openInApplication(page, link);
	await expectMessage(page, message);
	expect(page.url()).toBe(route);

	await openInApplication(page, 'mailto:other@example.com?bcc=hidden@example.com&body=other');
	await expect(question(page)).toBeVisible();
	await question(page).locator('.buttonNo').click();
	await expect(question(page)).toBeHidden();
	await expectMessage(page, message);

	await composer(page).locator('.button-minimize').click();
	await expect(composer(page)).toBeHidden();
	await openInApplication(page, 'mailto:other@example.com');
	await expect(question(page)).toBeVisible();
	await question(page).locator('.buttonNo').click();
	await expectMessage(page, message);

	await openInApplication(page, 'mailto:other@example.com?bcc=visible@example.com&body=other');
	await question(page).locator('.buttonYes').click();
	await expectMessage(page, { to: ['other@example.com'], bcc: ['visible@example.com'], body: 'other' });
	expect(page.url()).toBe(route);
});

test('mailto recipients are shown with the address that receives the message', async ({ authenticated }) => {
	const { page } = authenticated,
		encoded = text => '=?utf-8?B?' + Buffer.from(text).toString('base64') + '?=',
		// The server would read the first name as another recipient, the second one poses as an address
		names = '"Support <hidden@example.net>, x" <a@example.com>, "support@example.com" <b@example.net>, '
			+ encoded('x" <hidden@example.net>, "y') + ' <c@example.com>, ' + encoded(encoded('x" <hidden@example.net>, "y')) + ' <d@example.com>, ',
		// One address per link field passes the limit, 1000 would be shown
		expanded = '<' + encoded(Array.from({ length: 1000 }, (_, index) => 'u' + index + '@example.net').join()) + '>';
	await authenticated.open({ url: currentUrl('mailto:' + encodeURIComponent(names + expanded)) });
	const to = ['a@example.com', 'b@example.net', 'c@example.com', 'd@example.com'];
	await expectMessage(page, { to });
	expect(await composer(page).locator('.emailaddresses li[title] span').allTextContents()).toEqual(to);
});

test('keys typed into an open message do not answer the question of a mailto link with yes', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open({ url: currentUrl(link) });
	await expectMessage(page, message);
	for (const key of ['Space', 'Enter']) {
		await composer(page).locator('input[name="subject"]').focus();
		await openInApplication(page, 'mailto:other@example.com?body=other');
		await expect(question(page)).toBeVisible();
		await page.keyboard.press(key);
		await page.waitForTimeout(500);
		await page.keyboard.press(key);
		await expect(question(page)).toBeVisible();
		await expect(question(page).locator('.modal-body:focus')).toHaveCSS('outline-style', 'none');
		await expectMessage(page, message);
		await question(page).locator('.buttonNo').click();
		await expect(question(page)).toBeHidden();
	}
});

test('a password question takes the first keys, also after the question of a mailto link', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open({ url: currentUrl(link) });
	await expectMessage(page, message);
	await openInApplication(page, 'mailto:other@example.com');
	await question(page).locator('.buttonNo').click();
	await expect(question(page)).toBeHidden();
	expect(await page.evaluate(async () => {
		const dialog = document.querySelector('#V-PopupsAsk');
		window.rl.app.ask.password('Key', 'GLOBAL/OK', 1);
		while (!dialog.open) {
			await new Promise(resolve => setTimeout(resolve));
		}
		return document.activeElement.type;
	})).toBe('password');
});

test('a message that opens while the composer closes stays visible on a slow device', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open({ url: currentUrl(link) });
	await expectMessage(page, message);
	await page.waitForTimeout(500);
	await page.evaluate(async () => {
		const dialog = document.querySelector('#V-PopupsCompose'),
			closing = new Promise(resolve => dialog.addEventListener('transitionrun', resolve, { once: true }));
		dialog.querySelector('.button-minimize').click();
		await closing;
		window.rl.app.showMessageComposer();
		// The next frame comes after the end of the closing transition
		await new Promise(resolve => setTimeout(resolve, 5));
		for (const end = Date.now() + 400; Date.now() < end;);
	});
	await page.waitForTimeout(500);
	await expectMessage(page, message);
});

// The answers to SaveMessage and SendMessage wait until the test calls answer()
async function holdAnswers(page) {
	const requests = [];
	await page.route(url => url.search.startsWith('?/Json'), async route => {
		const data = 'POST' === route.request().method() ? route.request().postDataJSON() : {};
		if (!['SaveMessage', 'SendMessage'].includes(data.Action)) {
			return route.fallback();
		}
		const result = await new Promise(resolve => requests.push({ ...data, answer: resolve }));
		return route.fulfill({ json: { Action: data.Action, Result: result, code: result ? 0 : 999 } });
	});
	return requests;
}

const systemFolders = { drafts: 'Drafts', sent: 'Sent' },
	other = 'mailto:other@example.com?subject=other',
	otherMessage = { to: ['other@example.com'], subject: 'other' };

test('a mailto message does not take over the draft of the message it replaced', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open({ url: currentUrl(link), systemFolders });
	await expectMessage(page, message);
	const requests = await holdAnswers(page), save = composer(page).getByRole('button', { name: 'Save', exact: true });
	await save.click();
	await expect.poll(() => requests.length).toBe(1);
	await openInApplication(page, other);
	await question(page).locator('.buttonYes').click();
	await expectMessage(page, otherMessage);
	requests[0].answer({ folder: 'Drafts', uid: 41 });
	await page.waitForTimeout(500);
	await save.click();
	await expect.poll(() => requests.length).toBe(2);
	// The server deletes the message with this number after saving
	expect(requests.map(({ subject, messageFolder, messageUid }) => [subject, messageFolder, messageUid]))
		.toEqual([[message.subject, '', 0], ['other', '', 0]]);
	requests[1].answer({ folder: 'Drafts', uid: 42 });
});

for (const [outcome, sent] of [['sent', true], ['refused', false]]) {
	test(`a mailto link waits until the open message is ${outcome}`, async ({ authenticated }) => {
		const { page } = authenticated;
		await authenticated.open({ url: currentUrl(link), systemFolders });
		await expectMessage(page, message);
		const requests = await holdAnswers(page);
		await composer(page).getByRole('button', { name: 'Send', exact: true }).click();
		await expect.poll(() => requests.length).toBe(1);
		await openInApplication(page, other);
		await page.waitForTimeout(500);
		await expect(question(page).and(page.locator('[open]'))).toHaveCount(0);
		await expectMessage(page, message);
		requests[0].answer(sent);
		if (sent) {
			await expectMessage(page, otherMessage);
			await page.waitForTimeout(500);
			await expectMessage(page, otherMessage);
		} else {
			await question(page).locator('.buttonNo').click();
			await expectMessage(page, message);
		}
		await expectNoWaitingLink(page);
	});
}

for (const [button, errors] of [
	['Send', []], ['Send', [message.subject + '\n\nCan\'t send message']], ['Save', [message.subject + '\n\nCan\'t save message']]
]) {
	test(`a message closed after ${button} reports ${errors.length ? 'the failure' : 'nothing'} and leaves the next one alone`, async ({ authenticated }) => {
		const { page } = authenticated, buttons = name => composer(page).getByRole('button', { name, exact: true });
		await authenticated.open({ url: currentUrl(link), systemFolders });
		await expectMessage(page, message);
		const requests = await holdAnswers(page);
		await buttons(button).click();
		await expect.poll(() => requests.length).toBe(1);
		await openInApplication(page, other);
		await ('Send' === button ? buttons('Cancel').click() : expect(question(page)).toBeVisible());
		await question(page).locator('.buttonYes').click();
		await expectMessage(page, otherMessage);
		requests[0].answer(!errors.length);
		await page.waitForTimeout(500);
		await expectMessage(page, otherMessage);
		expect(await page.evaluate(() => window.__authenticatedFixtureAlerts)).toEqual(errors);
		await expect(composer(page).locator('.btn-danger:not(.button-delete)')).toHaveCount(0);
		await buttons('Send').click();
		await expect.poll(() => requests.map(({ Action, subject }) => [Action, subject]).slice(1)).toEqual([['SendMessage', 'other']]);
		requests[1].answer(true);
		await expect(composer(page)).toBeHidden();
	});
}

test('the application starts normally with unusable mailto links', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open();
	let loads = 1;
	for (const url of [
		'/#mailto=', '/?mailto', '/?mailto&to=%', '/#mailto=%E0%A4%A', currentUrl('javascript:alert(1)'),
		currentUrl('mailto:a@example.com?body=' + 'x'.repeat(33000)),
		currentUrl('mailto:' + 'a@example.com,'.repeat(501)),
		currentUrl('mailto:' + ':'.repeat(20000))
	]) {
		await page.goto('about:blank');
		await page.goto(origin + url);
		await mailboxLoaded(authenticated, ++loads);
		await expectNoComposer(page);
		expect(page.url()).toBe(origin + '/');
	}
	await page.goto('about:blank');
	await page.goto(origin + '/#mailto=mailto:a@example.com?subject=100%');
	await expectMessage(page, { to: ['a@example.com'], subject: '100%' });
	// Invalid base64 in the name
	await page.goto('about:blank');
	await page.goto(origin + currentUrl('mailto:%22%3D%3Futf-8%3FB%3F!%3F%3D%22%20%3Ca@example.com%3E'));
	await expectMessage(page, { to: ['a@example.com'] });
});

test('forced 2FA enrollment keeps a mailto link waiting', async ({ authenticated }) => {
	const { page } = authenticated;
	await authenticated.open({ url: currentUrl(link), forcedTwoFactor: true });
	await openInApplication(page, link);
	await expect(page).toHaveURL(origin + '/#/settings/security');
	await expect(composer(page)).toHaveCount(0);
	expect(await page.evaluate(() => sessionStorage.getItem('mailto'))).toContain('demo@example.com');
});

test('settings register the mailto handler without claiming success', async ({ authenticated }) => {
	const { page } = authenticated;
	await page.addInitScript(() => {
		window.registeredHandlers = [];
		navigator.registerProtocolHandler = (...args) => { window.registeredHandlers.push(args); };
	});
	await authenticated.open({ language: 'de' });
	await page.evaluate(() => window.hasher.setHash('settings'));
	const button = page.getByRole('button', { name: 'Für E-Mail-Links (mailto:) registrieren' });
	await button.click();
	expect(await page.evaluate(() => window.registeredHandlers)).toEqual([
		['mailto', origin + '/#mailto=%s', 'petuja.email']
	]);
	expect(await page.evaluate(() => window.__authenticatedFixtureAlerts)).toEqual([]);
	await expect(button).toBeVisible();
});
