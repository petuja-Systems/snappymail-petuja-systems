import { test, expect } from './login-fixture.mjs';

// Factor inputs are synthetic, but must never appear in failure traces or screenshots.
test.use({ trace: 'off', screenshot: 'off' });

const widths = [320, 375, 390];
const heights = [240, 320, 400, 480, 568, 667, 720, 844];
const variants = {
	short: { main: 'Authentication failed.', additional: '' },
	server: { main: 'Authentication failed.', additional: 'Authentication failed.' },
	multiline: {
		main: 'Authentication failed. Please check your account details and try again.',
		additional: 'The mail server rejected this login attempt. Please check your credentials before trying again.'
	},
	token: { main: 'Authentication failed.', additional: 'ServerIdentifierWithoutSpaces'.repeat(8) },
	hidden: { main: '', additional: '' }
};

test('factor modes keep one input, preserve native editing, and switch without another request', async ({ login }, testInfo) => {
	await login.page.setViewportSize({ width: 375, height: 720 });
	await login.open({ step: 'factor' });
	const authenticator = login.page.locator('#login-factor-code'),
		switchMode = login.page.locator('.login-factor-mode-switch');
	await expect(authenticator).toBeFocused();
	await expect(login.page.locator('[name="Code"]')).toHaveCount(1);
	const initialSelection = await login.page.evaluate(() => ({
		focused: window.__loginLayoutView.factorCodeFocused(),
		start: window.__loginLayoutView.factorCodeSelectionStart(),
		end: window.__loginLayoutView.factorCodeSelectionEnd()
	}));
	expect(initialSelection).toEqual({ focused: true, start: 0, end: 0 });
	await expect(login.page.locator('.login-factor-slot-caret:visible')).toHaveCount(1);
	await login.settle();
	await login.page.mouse.move(1, 1);
	const authenticatorScreenshot = testInfo.outputPath('factor-authenticator-empty.png');
	await login.page.screenshot({ path: authenticatorScreenshot });
	await testInfo.attach('factor-authenticator-empty', { path: authenticatorScreenshot, contentType: 'image/png' });

	await authenticator.fill('001234');
	const leadingZeroPreserved = await authenticator.evaluate(input => input.value.length === 6 && input.value.charAt(0) === '0');
	expect(leadingZeroPreserved).toBe(true);
	await expect(login.page.locator('.login-factor-slot-caret-end:visible')).toHaveCount(1);
	await authenticator.press('ArrowLeft');
	await expect.poll(() => login.page.evaluate(() => window.__loginLayoutView.factorCodeSelectionStart())).toBe(5);
	await expect(login.page.locator('.login-factor-slot-caret:visible')).toHaveCount(1);
	await authenticator.press('Shift+ArrowLeft');
	const selectedRange = await authenticator.evaluate(input => ({ start: input.selectionStart, end: input.selectionEnd }));
	expect(selectedRange).toEqual({ start: 4, end: 5 });
	await expect(login.page.locator('.login-factor-slot.is-selected')).toHaveCount(1);

	const slots = await login.page.locator('.login-factor-slots').boundingBox();
	await login.page.mouse.click(slots.x + slots.width / 2, slots.y + slots.height / 2);
	await expect.poll(() => login.page.evaluate(() => window.__loginLayoutView.factorCodeSelectionStart())).toBe(3);
	await login.page.touchscreen.tap(slots.x + slots.width * 0.66, slots.y + slots.height / 2);
	await expect.poll(() => login.page.evaluate(() => window.__loginLayoutView.factorCodeSelectionStart())).toBe(4);
	const valueRetained = await authenticator.evaluate(input => input.value.length === 6 && input.value.charAt(0) === '0');
	expect(valueRetained).toBe(true);
	await authenticator.press('Backspace');
	const backspaceMovedCaret = await authenticator.evaluate(input =>
		input.value.length === 5 && input.selectionStart === 3 && input.selectionEnd === 3);
	expect(backspaceMovedCaret).toBe(true);

	const actionsBeforeSwitch = [...login.actions];
	await switchMode.click();
	const recovery = login.page.locator('#login-recovery-code');
	await expect(recovery).toBeFocused();
	await expect(authenticator).toHaveCount(0);
	await expect(login.page.locator('[name="Code"]')).toHaveCount(1);
	expect(login.actions).toEqual(actionsBeforeSwitch);
	await login.settle();
	await login.page.mouse.move(1, 1);
	const recoveryScreenshot = testInfo.outputPath('factor-recovery-empty.png');
	await login.page.screenshot({ path: recoveryScreenshot });
	await testInfo.attach('factor-recovery-empty', { path: recoveryScreenshot, contentType: 'image/png' });
	const challengeRetained = await login.page.evaluate(() => Boolean(window.__loginLayoutView.challengeState));
	expect(challengeRetained).toBe(true);
	const recoveryAttributes = await recovery.evaluate(input => ({
		inputMode: input.getAttribute('inputmode'), pattern: input.getAttribute('pattern'), maximum: input.getAttribute('maxlength')
	}));
	expect(recoveryAttributes).toEqual({ inputMode: 'numeric', pattern: null, maximum: null });

	await recovery.fill('987654321');
	const recoveryLength = await recovery.evaluate(input => input.value.length);
	expect(recoveryLength).toBe(9);
	await login.page.locator('#V-Login button[type=submit]').click();
	await expect(login.page.locator('#V-Login > .alert')).toBeVisible();
	await expect(recovery).toBeFocused();
	const recoveryCodeCleared = await recovery.evaluate(input => '' === input.value);
	expect(recoveryCodeCleared).toBe(true);
	expect(login.actions).toEqual(['TwoFactorLoginBegin', 'TwoFactorLoginVerify']);

	const actionsBeforeReturn = [...login.actions];
	await switchMode.click();
	await expect(authenticator).toBeFocused();
	await expect(login.page.locator('[name="Code"]')).toHaveCount(1);
	expect(login.actions).toEqual(actionsBeforeReturn);

	await authenticator.fill('123456');
	await login.page.locator('#V-Login .login-back').click();
	await expect(login.page.locator('#login-password')).toBeFocused();
	const factorStateCleared = await login.page.evaluate(() =>
		!window.__loginLayoutView.factorCode() && !window.__loginLayoutView.challengeState);
	expect(factorStateCleared).toBe(true);
	expect(login.actions).toEqual([...actionsBeforeReturn, 'TwoFactorLoginAbort']);
});

test('authenticator input accepts formatted clipboard paste without dropping leading zeros', async ({ login, browserName }) => {
	test.skip('chromium' !== browserName, 'Clipboard permissions are exercised in Chromium only.');
	await login.open({ step: 'factor' });
	await login.page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: 'http://127.0.0.1:8789' });
	const input = login.page.locator('#login-factor-code');
	for (const formattedCode of ['001 234', '001-234']) {
		await input.fill('');
		await login.page.evaluate(value => navigator.clipboard.writeText(value), formattedCode);
		await input.press('Control+V');
		const normalized = await input.evaluate(element => element.value === '001234'
			&& element.selectionStart === 6 && element.selectionEnd === 6);
		expect(normalized).toBe(true);
		expect(login.actions).toEqual(['TwoFactorLoginBegin']);
		await expect(login.page.locator('.login-factor-slot-caret-end:visible')).toHaveCount(1);
	}
});

test('formatted authenticator input normalizes in every browser without submitting', async ({ login }) => {
	await login.open({ step: 'factor' });
	const input = login.page.locator('#login-factor-code'), verify = login.page.locator('.login-factor-actions button');
	for (const formatted of ['001 234', '001-234']) {
		await input.fill(formatted);
		const normalized = await input.evaluate(element => ({
			valueIsSixDigits: /^[0-9]{6}$/.test(element.value),
			leadingZeroRetained: element.value.charAt(0) === '0',
			caretAtEnd: element.selectionStart === 6 && element.selectionEnd === 6,
			slotsMatchInput: [...document.querySelectorAll('.login-factor-slot-value')]
				.every((slot, index) => slot.textContent === element.value.charAt(index))
		}));
		expect(normalized).toEqual({
			valueIsSixDigits: true, leadingZeroRetained: true, caretAtEnd: true, slotsMatchInput: true
		});
		await expect(verify).toBeEnabled();
		expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	}
});

test('authenticator digits render immediately and replace the selected range at the actual caret', async ({ login }) => {
	await login.open({ step: 'factor' });
	const input = login.page.locator('#login-factor-code');
	await input.pressSequentially('0');
	expect(await input.evaluate(element => '0' === element.value)).toBe(true);
	expect(await login.page.locator('.login-factor-slot-value').nth(0)
		.evaluate(element => '0' === element.textContent)).toBe(true);
	await input.fill('112233');
	await input.evaluate(element => element.setSelectionRange(2, 4));
	await input.pressSequentially('98');
	const replaced = await input.evaluate(element => element.value === '119833'
		&& element.selectionStart === 4 && element.selectionEnd === 4);
	expect(replaced).toBe(true);
	await expect(login.page.locator('.login-factor-slot.is-active')).toHaveCount(1);
	await expect(login.page.locator('.login-factor-slot').nth(4)).toHaveClass(/is-active/);
});

test('new authenticator digits start hidden instead of flashing before their entry animation', async ({ login }) => {
	await login.open({ step: 'factor' });
	const startOpacities = (before, after) => login.page.locator('#login-factor-code').evaluate((input, [from, to]) => {
		const values = [...document.querySelectorAll('.login-factor-slot-value')], type = value => {
			input.value = value;
			input.setSelectionRange(value.length, value.length);
			input.dispatchEvent(new Event('input', { bubbles: true }));
		};
		type(from);
		values.flatMap(value => value.getAnimations()).forEach(animation => animation.finish());
		type(to);
		return values.slice(from.length, to.length).map(value => Number(getComputedStyle(value).opacity));
	}, [before, after]);
	for (const [before, after] of [['', '1'], ['123', '1234'], ['12345', '123456'], ['', '123456']]) {
		const opacities = await startOpacities(before, after);
		expect(opacities).toHaveLength(after.length - before.length);
		for (const opacity of opacities) expect(opacity).toBeLessThan(0.05);
	}
	await expect.poll(() => login.page.locator('.login-factor-slot-value')
		.evaluateAll(values => values.every(value => '1' === getComputedStyle(value).opacity))).toBe(true);
});

test('authenticator input keeps the native mobile paste menu available', async ({ login }) => {
	await login.open({ step: 'factor' });
	const input = login.page.locator('#login-factor-code');
	await expect(input).toBeFocused();
	// WebKit on iOS suppresses the edit menu below an opacity of 0.01, compared after float rounding.
	expect(await input.evaluate(element => Math.fround(Number(getComputedStyle(element).opacity)))).toBeGreaterThanOrEqual(0.01);
	await input.evaluate(element => {
		const native = element.setSelectionRange;
		window.__selectionChanges = 0;
		element.setSelectionRange = function (...range) {
			window.__selectionChanges++;
			return native.apply(this, range);
		};
	});
	// Changing the selection after a tap would close the menu that the tap opened.
	const box = await input.boundingBox();
	await login.page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
	await login.page.waitForTimeout(100);
	expect(await login.page.evaluate(() => window.__selectionChanges)).toBe(0);
	await expect(input).toBeFocused();
});

// The icon is a pseudo element, so a real element of the same size takes its place for the measurement.
const closeIconGeometry = button => button.evaluate(element => {
	const icon = getComputedStyle(element, '::before'), probe = document.createElement('i'), name = element.dataset.uiIcon;
	for (const property of ['display', 'width', 'height', 'margin', 'vertical-align']) {
		probe.style.setProperty(property, icon.getPropertyValue(property));
	}
	delete element.dataset.uiIcon;
	element.append(probe);
	const outer = element.getBoundingClientRect(), inner = probe.getBoundingClientRect();
	probe.remove();
	element.dataset.uiIcon = name;
	return {
		x: Math.abs(outer.left + outer.width / 2 - inner.left - inner.width / 2),
		y: Math.abs(outer.top + outer.height / 2 - inner.top - inner.height / 2),
		width: outer.width, height: outer.height, icon: inner.width
	};
});

test('close icons are centered in the language dialog and the login error', async ({ login }) => {
	for (const language of ['de', 'ar']) {
		await login.open({ language });
		await login.page.locator('.language-button').click();
		const close = login.page.locator('#V-PopupsLanguages > header .close');
		await expect(close).toBeVisible();
		await login.settle();
		const dialog = await closeIconGeometry(close);
		expect(dialog.x).toBeLessThanOrEqual(0.5);
		expect(dialog.y).toBeLessThanOrEqual(0.5);
		expect(dialog).toMatchObject({ width: 30, height: 30, icon: 16 });
		await close.click();
		await expect(close).toBeHidden();

		await login.fail('primary');
		const alert = await closeIconGeometry(login.page.locator('#V-Login > .alert .close'));
		expect(alert.x).toBeLessThanOrEqual(0.5);
		expect(alert.y).toBeLessThanOrEqual(0.5);
	}
});

test('language icon is centered in its hover area', async ({ login }) => {
	for (const language of ['en', 'ar']) {
		await login.open({ language });
		const offset = await login.page.locator('.language-button').evaluate(button => {
			const icon = button.querySelector('[data-ui-icon]'), outer = button.getBoundingClientRect(),
				inner = icon.getBoundingClientRect(), glyph = getComputedStyle(icon, '::before');
			return {
				x: Math.abs(outer.left + outer.width / 2 - inner.left - inner.width / 2),
				y: Math.abs(outer.top + outer.height / 2 - inner.top - inner.height / 2),
				unusedWidth: Math.abs(inner.width - Number.parseFloat(glyph.width)),
				unusedHeight: Math.abs(inner.height - Number.parseFloat(glyph.height))
			};
		});
		for (const value of Object.values(offset)) expect(value).toBeLessThanOrEqual(0.5);
	}
});

test('authenticator caret centers in its slot and recovery switch matches the mockup', async ({ login }) => {
	await login.open({ language: 'de', step: 'factor' });
	const input = login.page.locator('#login-factor-code'),
		caret = login.page.locator('.login-factor-slot-caret:visible'),
		slot = login.page.locator('.login-factor-slot').first(),
		switchMode = login.page.locator('.login-factor-mode-switch');
	await expect(input).toBeFocused();
	await login.page.mouse.move(1, 1);
	await login.settle();
	const state = await input.evaluate(element => {
		const caretElement = element.parentElement.querySelector('.login-factor-slot-caret'),
			slotElement = caretElement.closest('.login-factor-slot'),
			caretBounds = caretElement.getBoundingClientRect(),
			slotBounds = slotElement.getBoundingClientRect(),
			containerStyle = getComputedStyle(element.parentElement),
			modeSwitch = document.querySelector('.login-factor-mode-switch'),
			switchBounds = modeSwitch.getBoundingClientRect(),
			switchParentBounds = modeSwitch.parentElement.getBoundingClientRect(),
			switchStyle = getComputedStyle(modeSwitch),
				switchTextStyle = getComputedStyle(modeSwitch.querySelector('span')),
			submitButton = document.querySelector('#V-Login .login-factor-actions button[type="submit"]'),
			submitBounds = submitButton.getBoundingClientRect(),
			backButton = document.querySelector('#V-Login .login-back'),
			backStyle = getComputedStyle(backButton),
			labelStyle = getComputedStyle(document.querySelector('.login-factor-control label'));
		return {
			caretCenterOffset: Math.abs((caretBounds.left + caretBounds.width / 2)
				- (slotBounds.left + slotBounds.width / 2)),
			containerBorderWidth: containerStyle.borderWidth,
			slotBorderWidth: getComputedStyle(slotElement).borderWidth,
			switchCopy: modeSwitch.innerText.trim(),
			switchFollowsSubmit: Boolean(submitButton.compareDocumentPosition(modeSwitch)
				& Node.DOCUMENT_POSITION_FOLLOWING),
			switchBelowSubmit: switchBounds.top >= submitBounds.bottom,
			switchCenterOffset: Math.abs((switchBounds.left + switchBounds.width / 2)
				- (switchParentBounds.left + switchParentBounds.width / 2)),
			switchMinHeight: Number.parseFloat(switchStyle.minHeight),
			switchColor: switchStyle.color,
			switchTextColor: switchTextStyle.color,
			switchHovered: modeSwitch.matches(':hover'),
			switchFocused: document.activeElement === modeSwitch,
			mutedTextColor: labelStyle.color,
			switchTextDecoration: switchStyle.textDecorationLine,
			loginTextColor: getComputedStyle(document.querySelector('#login-factor-title')).color,
			backFollowsSwitch: Boolean(modeSwitch.compareDocumentPosition(backButton)
				& Node.DOCUMENT_POSITION_FOLLOWING),
			backMinHeight: Number.parseFloat(backStyle.minHeight),
			backBorderWidth: backStyle.borderWidth,
			backColor: backStyle.color,
			backBoxShadow: backStyle.boxShadow,
			backTextTransform: backStyle.textTransform
		};
	});
	await expect(caret).toHaveCount(1);
	await expect(slot).toHaveClass(/is-active/);
	expect(state.caretCenterOffset).toBeLessThanOrEqual(1);
	expect(state.containerBorderWidth).toBe('0px');
	expect(state.slotBorderWidth).toBe('1px');
	expect(state.switchCopy).toBe('Stattdessen Wiederherstellungscode verwenden');
	expect(state.switchFollowsSubmit).toBe(true);
	expect(state.switchBelowSubmit).toBe(true);
	expect(state.switchCenterOffset).toBeLessThanOrEqual(1);
	expect(state.switchMinHeight).toBeGreaterThanOrEqual(44);
	expect(state.switchHovered).toBe(false);
	expect(state.switchFocused).toBe(false);
	expect(state.switchColor).toBe(state.mutedTextColor);
	expect(state.switchTextColor).toBe(state.mutedTextColor);
	expect(state.switchTextDecoration).toBe('none');
	expect(state.backFollowsSwitch).toBe(true);
	expect(state.backMinHeight).toBeGreaterThanOrEqual(44);
	expect(state.backBorderWidth).toBe('0px');
	expect(state.backColor).toBe(state.mutedTextColor);
	expect(state.backBoxShadow).toBe('none');
	expect(state.backTextTransform).toBe('none');

	await switchMode.hover();
	await login.settle();
	const hoverColors = await switchMode.evaluate(element => ({
		parent: getComputedStyle(element).color,
		text: getComputedStyle(element.querySelector('span')).color
	}));
	expect(hoverColors.parent).toBe(state.loginTextColor);
	expect(hoverColors.text).toBe(hoverColors.parent);

	await login.page.mouse.move(1, 1);
	await input.press('Tab');
	await expect(switchMode).toBeFocused();
	await login.settle();
	const focusColors = await switchMode.evaluate(element => ({
		parent: getComputedStyle(element).color,
		text: getComputedStyle(element.querySelector('span')).color,
		outline: getComputedStyle(element).outlineStyle,
		outlineWidth: getComputedStyle(element).outlineWidth
	}));
	expect(focusColors.parent).toBe(state.loginTextColor);
	expect(focusColors.text).toBe(focusColors.parent);
	expect(focusColors.outline).not.toBe('none');
	expect(focusColors.outlineWidth).toBe('2px');
});

test('complete factor window matches both mockup states at desktop and mobile', async ({ login }, testInfo) => {
	const page = login.page;
	for (const state of [
		{name: 'desktop-authenticator-empty', mode: 'authenticator', width: 1920, height: 1080},
		{name: 'mobile-authenticator-empty', mode: 'authenticator', width: 375, height: 812},
		{name: 'desktop-recovery-empty', mode: 'recovery', width: 1920, height: 1080},
		{name: 'mobile-recovery-empty', mode: 'recovery', width: 375, height: 812}
	]) {
		await login.open({language: 'de', step: 'factor'});
		await page.setViewportSize({width: state.width, height: state.height});
		if ('recovery' === state.mode) {
			await page.locator('.login-factor-mode-switch').click();
			await expect(page.locator('#login-recovery-code')).toBeFocused();
			await expect(page.locator('#login-recovery-code')).toHaveValue('');
		} else {
			await expect(page.locator('#login-factor-code')).toBeFocused();
			await expect(page.locator('#login-factor-code')).toHaveValue('');
		}
		await login.settle();
		const expectedTitle = state.mode === 'recovery' ? 'Wiederherstellungscode verwenden' : 'Zwei-Faktor-Authentifizierung';
		const hiddenTitle = state.mode === 'recovery' ? '#login-factor-title' : '#login-factor-recovery-title';
		const activeTitle = state.mode === 'recovery' ? '#login-factor-recovery-title' : '#login-factor-title';
		await expect(page.getByRole('heading', {name: expectedTitle, exact: true})).toBeVisible();
		await expect(page.locator(activeTitle)).toHaveAccessibleName(expectedTitle);
		await expect(page.locator(activeTitle)).toBeVisible();
		await expect(page.locator(hiddenTitle)).toBeHidden();
		const activeInstruction = page.locator('#login-factor-instruction span:visible');
		const hiddenInstruction = page.locator('#login-factor-instruction span:not(:visible)');
		await expect(activeInstruction).toHaveText(
			state.mode === 'recovery'
				? 'Geben Sie einen Ihrer Wiederherstellungscodes ein, um sich anzumelden. Jeder Code kann nur einmal verwendet werden.'
				: 'Geben Sie den 6-stelligen Code aus Ihrer Authenticator-App ein.');
		await expect(hiddenInstruction).toBeHidden();
		if ('recovery' === state.mode) {
			await expect(page.locator('#login-recovery-code')).toHaveAttribute('placeholder', 'Wiederherstellungscode');
			await expect(page.locator('.login-factor-mode-switch span:visible'))
				.toHaveText('Stattdessen Authenticator-Code verwenden');
			await expect(page.locator('.login-factor-mode-switch span:not(:visible)')).toBeHidden();
		}
		const footerBounds = await page.locator('.login-footer').boundingBox();
		const versionBounds = await page.locator('.login-product-version').boundingBox();
		const versionPosition = await page.locator('.login-product-version').evaluate(element => getComputedStyle(element).position);
		expect(versionBounds.y).toBeGreaterThanOrEqual(footerBounds.y + footerBounds.height);
		expect(Math.abs((versionBounds.x + versionBounds.width / 2) - (page.viewportSize().width / 2))).toBeLessThanOrEqual(1);
		if (state.width >= 900 && state.height >= 700) {
			expect(versionPosition).toBe('static');
		}
		const screenshot = testInfo.outputPath(state.name + '.png');
		await page.screenshot({path: screenshot});
		await testInfo.attach(state.name, {path: screenshot, contentType: 'image/png'});
	}
});

test('authenticator pointer caret follows visual slot order in RTL', async ({ login }) => {
	await login.open({ language: 'ar', step: 'factor' });
	const input = login.page.locator('#login-factor-code'), slots = login.page.locator('.login-factor-slot');
	await input.fill('012345');
	const bounds = await slots.evaluateAll(elements => elements.map(element => {
		const rect = element.getBoundingClientRect();
		return {left: rect.left, right: rect.right, top: rect.top, height: rect.height};
	}));
	expect(bounds).toHaveLength(6);
	for (let index = 1; index < bounds.length; index++) {
		expect(bounds[index].left).toBeGreaterThan(bounds[index - 1].left);
	}

	await login.page.mouse.click(bounds[0].left + (bounds[0].right - bounds[0].left) * 0.75,
		bounds[0].top + bounds[0].height / 2);
	await expect.poll(() => input.evaluate(element => element.selectionStart)).toBe(1);
	await expect(slots.nth(1)).toHaveClass(/is-active/);

	const last = bounds.at(-1);
	await login.page.mouse.click(last.left + (last.right - last.left) * 0.75, last.top + last.height / 2);
	await expect.poll(() => input.evaluate(element => element.selectionStart)).toBe(6);
	await expect(login.page.locator('.login-factor-slot-caret-end:visible')).toHaveCount(1);
});

test('incomplete Enter is announced inline and complete invalid TOTP can be retried', async ({ login }) => {
	await login.open({ step: 'factor' });
	const input = login.page.locator('#login-factor-code'), error = login.page.locator('#login-factor-code-error'),
		verify = login.page.locator('.login-factor-actions button');
	await expect(verify).toBeDisabled();
	await input.pressSequentially('12');
	await expect(verify).toBeDisabled();
	await input.press('Enter');
	await expect(input).toHaveAttribute('aria-invalid', 'true');
	await expect(error).toBeVisible();
	await expect(error).not.toHaveText('');
	expect(await input.getAttribute('aria-describedby')).toContain('login-factor-code-error');
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);

	await input.fill('123456');
	await expect(verify).toBeEnabled();
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	await input.press('Enter');
	await expect(login.page.locator('#V-Login > .alert')).toBeVisible();
	const factorCodeCleared = await input.evaluate(element => '' === element.value);
	expect(factorCodeCleared).toBe(true);
	expect(login.actions).toEqual(['TwoFactorLoginBegin', 'TwoFactorLoginVerify']);
	expect(login.verifyRequests).toEqual([{
		codeLength: 6, sixAsciiDigits: true, startsWithZero: false, challengePresent: true, recoveryLength: false
	}]);

	await input.fill('012345');
	await login.page.locator('#V-Login button[type=submit]').click();
	await expect(login.page.locator('#V-Login > .alert')).toBeVisible();
	expect(login.actions).toEqual(['TwoFactorLoginBegin', 'TwoFactorLoginVerify', 'TwoFactorLoginVerify']);
	expect(login.verifyRequests[1]).toEqual({
		codeLength: 6, sixAsciiDigits: true, startsWithZero: true, challengePresent: true, recoveryLength: false
	});
});

test('authenticator verification is not sent without a challenge', async ({ login }) => {
	await login.open({ step: 'factor' });
	await login.page.evaluate(() => { window.__loginLayoutView.challengeState = null; });
	await login.page.locator('#login-factor-code').fill('123456');
	await login.page.locator('#V-Login button[type=submit]').click();
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	expect(login.verifyRequests).toEqual([]);
});

test('verify button is enabled for six authenticator digits and disabled while verification runs', async ({ login }) => {
	await login.open({ step: 'factor' });
	const input = login.page.locator('#login-factor-code'), verify = login.page.locator('.login-factor-actions button');
	await input.pressSequentially('12345');
	await expect(verify).toBeDisabled();
	await input.pressSequentially('6');
	await expect(verify).toBeEnabled();
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);

	await login.delayNextVerify(750);
	await input.press('Enter');
	await expect(input).toBeDisabled();
	await expect(verify).toBeDisabled();
	await expect(login.page.locator('#V-Login > .alert')).toBeVisible();
	await expect(input).toBeEnabled();
});

test('recovery button accepts any nonempty value without a client length limit', async ({ login }) => {
	await login.open({ step: 'factor' });
	await login.page.locator('.login-factor-mode-switch').click();
	const input = login.page.locator('#login-recovery-code'),
		verify = login.page.locator('#V-Login .login-factor-actions button[type="submit"]');
	await expect(verify).toBeDisabled();
	await input.fill('x');
	await expect(verify).toBeEnabled();
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	await input.fill('');
	await expect(verify).toBeDisabled();
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	await input.fill('x');
	await login.delayNextVerify(750);
	await verify.click();
	await expect(input).toBeDisabled();
	await expect(verify).toBeDisabled();
	await expect(input).toBeEnabled();
	expect(login.actions).toEqual(['TwoFactorLoginBegin', 'TwoFactorLoginVerify']);
});

test('reduced motion suppresses authenticator entry animation', async ({ login }) => {
	await login.open({ step: 'factor' });
	await login.page.emulateMedia({ reducedMotion: 'reduce' });
	const input = login.page.locator('#login-factor-code');
	await input.fill('12');
	const motion = await input.evaluate(element => ({
		mediaMatches: matchMedia('(prefers-reduced-motion: reduce)').matches,
		runningDigitAnimations: [...document.querySelectorAll('.login-factor-slot-value')]
			.flatMap(value => value.getAnimations()).filter(animation => 'running' === animation.playState).length,
		transitionSeconds: Number.parseFloat(getComputedStyle(element.parentElement.querySelector('.login-factor-slot')).transitionDuration),
		controlAnimationSeconds: Number.parseFloat(getComputedStyle(element.closest('.login-factor-step')
			.querySelector('.login-factor-control')).animationDuration)
	}));
	expect(motion.mediaMatches).toBe(true);
	expect(motion.runningDigitAnimations).toBe(0);
	expect(motion.transitionSeconds).toBeLessThanOrEqual(0.00001);
	expect(motion.controlAnimationSeconds).toBeLessThanOrEqual(0.00001);
});

test('recovery entry waits for explicit Enter and submits through the native form', async ({ login }) => {
	await login.open({ step: 'factor' });
	await login.page.locator('.login-factor-mode-switch').click();
	const recovery = login.page.locator('#login-recovery-code');
	await expect(recovery).toBeFocused();
	await recovery.fill('987654321');
	expect(login.actions).toEqual(['TwoFactorLoginBegin']);
	await recovery.press('Enter');
	await expect(login.page.locator('#V-Login > .alert')).toBeVisible();
	await expect(recovery).toBeFocused();
	const recoveryCodeCleared = await recovery.evaluate(input => '' === input.value);
	expect(recoveryCodeCleared).toBe(true);
	expect(login.actions).toEqual(['TwoFactorLoginBegin', 'TwoFactorLoginVerify']);
});

test('authenticator input remains readable in forced-colors mode', async ({ login }) => {
	await login.open({ step: 'factor' });
	await login.page.emulateMedia({ forcedColors: 'active' });
	const input = login.page.locator('#login-factor-code');
	await expect(input).toBeFocused();
	const forcedColorsState = await input.evaluate(element => ({
		mediaMatches: matchMedia('(forced-colors: active)').matches,
		opacity: getComputedStyle(element).opacity,
		color: getComputedStyle(element).color,
		outlineStyle: getComputedStyle(element).outlineStyle,
		outlineWidth: getComputedStyle(element).outlineWidth,
		slotsDisplay: getComputedStyle(element.parentElement.querySelector('.login-factor-slots')).display
	}));
	expect(forcedColorsState.mediaMatches).toBe(true);
	expect(forcedColorsState.opacity).toBe('1');
	expect(forcedColorsState.color).not.toBe('rgba(0, 0, 0, 0)');
	expect(forcedColorsState.outlineStyle).not.toBe('none');
	expect(forcedColorsState.outlineWidth).toBe('2px');
	expect(forcedColorsState.slotsDisplay).toBe('none');
});

async function geometry(login, label) {
	await login.settle();
	const result = await login.page.evaluate(() => {
		const root = document.querySelector('#V-Login'), alert = root.querySelector(':scope > .alert');
		const brand = root.querySelector('.login-brand h1');
		const rect = element => {
			const r = element.getBoundingClientRect();
			return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, width: r.width, height: r.height };
		};
		const textRects = element => {
			const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT), boxes = [];
			while (walker.nextNode()) {
				const node = walker.currentNode;
				if (!node.textContent.trim() || node.parentElement.closest('.close')) continue;
				const range = document.createRange();
				range.selectNodeContents(node);
				for (const r of range.getClientRects()) {
					if (r.width && r.height) boxes.push({ top: r.top, bottom: r.bottom, left: r.left, right: r.right });
				}
			}
			return boxes;
		};
		const style = getComputedStyle(alert), a = rect(alert);
		const value = name => parseFloat(style[name]) || 0;
		return {
			viewport: { width: innerWidth, height: innerHeight, visualHeight: visualViewport?.height, scale: visualViewport?.scale },
			root: { ...rect(root), scrollWidth: root.scrollWidth, clientWidth: root.clientWidth,
				scrollHeight: root.scrollHeight, clientHeight: root.clientHeight, scrollTop: root.scrollTop },
			brand: {
				...rect(brand), clientWidth: brand.clientWidth,
				scrollWidth: brand.scrollWidth, text: textRects(brand)
			},
			alert: a, hidden: alert.hidden,
			content: {
				left: a.left + value('borderLeftWidth') + value('paddingLeft'),
				right: a.right - value('borderRightWidth') - value('paddingRight'),
				top: a.top + value('borderTopWidth') + value('paddingTop'),
				bottom: a.bottom - value('borderBottomWidth') - value('paddingBottom')
			},
			text: textRects(alert), desc: rect(root.querySelector('.descWrapper')),
			descText: textRects(root.querySelector('.descWrapper')), form: rect(root.querySelector('form')),
			fontSize: style.fontSize, lineHeight: style.lineHeight, flexShrink: style.flexShrink,
			additionalVisible: getComputedStyle(alert.querySelector('p')).display !== 'none'
		};
	});
	login.measurements.push({ label, ...result });
	return result;
}

function contained(result, { enlarged = false, additionalExpected = true } = {}) {
	const tolerance = 1; // CSS-pixel rounding differs between browser engines.
	if (result.hidden) {
		expect(result.alert.height, 'Hidden alert must reserve no space').toBe(0);
		expect(result.text).toHaveLength(0);
	} else {
		expect(result.text.length, 'Visible alert must contain measured text').toBeGreaterThan(0);
		expect(result.additionalVisible, 'Additional server message visibility').toBe(additionalExpected);
		for (const text of result.text) {
			expect(text.top, 'Text above alert content box').toBeGreaterThanOrEqual(result.content.top - tolerance);
			expect(text.bottom, 'Text below alert content box').toBeLessThanOrEqual(result.content.bottom + tolerance);
			expect(text.left, 'Text left of alert content box').toBeGreaterThanOrEqual(result.content.left - tolerance);
			expect(text.right, 'Text right of alert content box').toBeLessThanOrEqual(result.content.right + tolerance);
		}
		expect(result.alert.bottom, 'Alert overlaps form').toBeLessThanOrEqual(result.form.top + tolerance);
	}
	const nextTop = result.hidden ? result.form.top : result.alert.top;
	for (const text of result.descText) {
		expect(text.bottom, 'Description overlaps next item').toBeLessThanOrEqual(nextTop + tolerance);
	}
	expect(result.brand.left, 'Brand heading begins outside the login panel').toBeGreaterThanOrEqual(result.root.left - tolerance);
	expect(result.brand.right, 'Brand heading ends outside the login panel').toBeLessThanOrEqual(result.root.right + tolerance);
	expect(result.brand.scrollWidth, 'Brand heading text overflows its box').toBeLessThanOrEqual(result.brand.clientWidth + tolerance);
	for (const text of result.brand.text) {
		expect(text.left, 'Brand heading text begins outside the login panel').toBeGreaterThanOrEqual(result.root.left - tolerance);
		expect(text.right, 'Brand heading text ends outside the login panel').toBeLessThanOrEqual(result.root.right + tolerance);
	}
	if (!enlarged) expect(result.root.scrollWidth, 'Horizontal page overflow').toBeLessThanOrEqual(result.root.clientWidth + tolerance);
	expect(result.alert.width).toBeLessThanOrEqual(result.form.width + tolerance);
}

async function reachable(login) {
	const page = login.page;
	await page.locator('#V-Login').evaluate(element => { element.scrollTop = 0; });
	await login.settle();
	const start = await page.locator('#V-Login .login-brand').boundingBox();
	expect(start.y, 'First item must be scroll-reachable').toBeGreaterThanOrEqual(-1);
	expect(start.y, 'First item below viewport').toBeLessThan(page.viewportSize().height);
	expect(start.y + start.height, 'First item above viewport').toBeGreaterThan(0);
	await page.locator('#V-Login').evaluate(element => { element.scrollTop = element.scrollHeight; });
	await login.settle();
	const end = await page.locator('.login-product-version').boundingBox();
	expect(end.y + end.height, 'Last item must be scroll-reachable').toBeLessThanOrEqual(page.viewportSize().height + 1);
	expect(end.y, 'Last item below viewport').toBeLessThan(page.viewportSize().height);
	expect(end.y + end.height, 'Last item above viewport').toBeGreaterThan(0);
	for (const selector of ['#V-Login button[type=submit]:not(:disabled):visible', '.login-footer a']) {
		const items = page.locator(selector);
		for (let i = 0; i < await items.count(); i++) {
			const item = items.nth(i);
			await item.focus();
			await expect(item).toBeFocused();
			await login.settle();
			const box = await item.boundingBox();
			expect(box.y + box.height, 'Focused control above viewport').toBeGreaterThan(0);
			expect(box.y, 'Focused control below viewport').toBeLessThan(page.viewportSize().height);
		}
	}
}

for (const step of ['primary', 'factor']) {
	for (const [name, text] of Object.entries(variants)) {
		test(step + ': ' + name + ' error at narrow widths and short heights', async ({ login }) => {
			await login.open({ step });
			if (name !== 'hidden') await login.fail(step);
			await login.text(text.main, text.additional);
			for (const width of widths) {
				for (const height of heights) {
					await login.page.setViewportSize({ width, height });
					contained(await geometry(login, width + 'x' + height), { additionalExpected: Boolean(text.additional) });
					await reachable(login);
				}
			}
		});
	}
	test(step + ': real error response, close, and retry', async ({ login }, testInfo) => {
		await login.page.setViewportSize({ width: 375, height: 480 });
		await login.open({ step });
		await login.fail(step);
		await expect(login.page.locator('#V-Login > .alert p')).toContainText('Authentication failed.');
		if ('factor' === step) {
			await expect(login.page.locator('#V-Login > .alert')).toContainText('If you have just used it, wait for the next one.');
		}
		contained(await geometry(login, 'real-response'));
		await login.page.locator('#V-Login').evaluate(element => { element.scrollTop = 0; });
		const screenshot = testInfo.outputPath('login-error.png');
		await login.page.screenshot({ path: screenshot });
		await testInfo.attach('login-error', { path: screenshot, contentType: 'image/png' });
		expect(login.actions).toEqual(step === 'factor'
			? ['TwoFactorLoginBegin', 'TwoFactorLoginVerify'] : ['TwoFactorLoginBegin']);
		await login.page.locator('#V-Login > .alert .close').click();
		await expect(login.page.locator('#V-Login > .alert')).toBeHidden();
		contained(await geometry(login, 'closed'));
		await login.fail(step);
		contained(await geometry(login, 'retry'));
		await reachable(login);
	});
}

for (const language of ['en', 'de', 'ar']) {
	for (const step of ['primary', 'factor']) {
		test(language + ': ' + step + ' enlarged text and localized server errors', async ({ login }) => {
			await login.open({ language, step });
			await login.fail(step);
			await expect(login.page.locator('html')).toHaveAttribute('dir', language === 'ar' ? 'rtl' : 'ltr');
			for (const fontSize of [16, 20, 32]) {
				await login.page.evaluate(size => { document.documentElement.style.fontSize = size + 'px'; }, fontSize);
				for (const width of widths) {
					await login.page.setViewportSize({ width, height: 320 });
					contained(await geometry(login, language + ':' + width + ':font-' + fontSize), { enlarged: fontSize > 16 });
					await reachable(login);
				}
			}
		});
	}
}

test('tablet, desktop and landscape retain centered or scrollable content', async ({ login }) => {
	await login.open();
	await login.fail('primary');
	for (const viewport of [
		{ width: 768, height: 1024 }, { width: 1440, height: 900 },
		{ width: 844, height: 390 }, { width: 667, height: 320 }
	]) {
		await login.page.setViewportSize(viewport);
		contained(await geometry(login, 'wide:' + viewport.width + 'x' + viewport.height));
		await reachable(login);
	}
});

test('authenticator and recovery fields fit mobile, tablet and desktop viewports', async ({ login }) => {
	await login.open({ step: 'factor' });
	const page = login.page;
	const switchMode = page.locator('.login-factor-mode-switch');
	const viewports = [
		{ width: 320, height: 667 }, { width: 375, height: 667 },
		{ width: 768, height: 1024 }, { width: 1440, height: 900 }
	];
	const actionsBeforeResize = [...login.actions];

	for (const mode of [
		{ active: '#login-factor-code', inactive: '#login-recovery-code' },
		{ active: '#login-recovery-code', inactive: '#login-factor-code' }
	]) {
		if (mode.active === '#login-recovery-code') await switchMode.click();
		await expect(page.locator(mode.active)).toBeVisible();
		await expect(page.locator(mode.active)).toBeFocused();
		await expect(page.locator(mode.inactive)).toHaveCount(0);
		await expect(page.locator('[name="Code"]')).toHaveCount(1);

		for (const viewport of viewports) {
			await page.setViewportSize(viewport);
			await login.settle();
			await expect(page.locator(mode.active)).toBeFocused();
			const geometry = await page.locator('#V-Login').evaluate((root, selector) => {
				const form = root.querySelector('form').getBoundingClientRect();
				const input = root.querySelector(selector).getBoundingClientRect();
				const panel = root.getBoundingClientRect();
				return {
					form: { left: form.left, right: form.right },
					input: { left: input.left, right: input.right, width: input.width },
					panel: { left: panel.left, right: panel.right, scrollWidth: root.scrollWidth, clientWidth: root.clientWidth }
				};
			}, mode.active);
			expect(geometry.input.width).toBeGreaterThan(0);
			expect(geometry.input.left).toBeGreaterThanOrEqual(geometry.form.left - 1);
			expect(geometry.input.right).toBeLessThanOrEqual(geometry.form.right + 1);
			expect(geometry.panel.scrollWidth).toBeLessThanOrEqual(geometry.panel.clientWidth + 1);
			expect(geometry.input.left).toBeGreaterThanOrEqual(geometry.panel.left - 1);
			expect(geometry.input.right).toBeLessThanOrEqual(geometry.panel.right + 1);
			expect(login.actions).toEqual(actionsBeforeResize);
		}
	}

	await switchMode.click();
	await expect(page.locator('#login-factor-code')).toBeFocused();
	await expect(page.locator('#login-recovery-code')).toHaveCount(0);
	expect(login.actions).toEqual(actionsBeforeResize);
});

test('admin login retains the shared absolute alert layout', async ({ login }) => {
	await login.open({ admin: true });
	await login.page.locator('#V-AdminLogin input[name=Login]').fill('synthetic-admin');
	await login.page.locator('#V-AdminLogin input[name=Password]').fill('synthetic-layout-password');
	await login.page.locator('#V-AdminLogin button').click();
	await expect(login.page.locator('#V-AdminLogin .alert')).toHaveText(/.+/);
	await login.settle();
	const metrics = await login.page.locator('#V-AdminLogin').evaluate(root => {
		const style = getComputedStyle(root.querySelector('.alert'));
		return { display: getComputedStyle(root).display, position: style.position,
			flexShrink: style.flexShrink, overflowWrap: style.overflowWrap };
	});
	expect(metrics).toEqual({ display: 'block', position: 'absolute', flexShrink: '1', overflowWrap: 'normal' });
});

test.describe('normal motion', () => {
	test('2FA failure settles without overlap or changing focus', async ({ login }) => {
		await login.page.setViewportSize({ width: 320, height: 480 });
		await login.open({ step: 'factor' });
		await login.fail('factor');
		contained(await geometry(login, 'normal-motion'));
		await expect(login.page.locator('#login-factor-code')).toBeFocused();
		await expect(login.page.locator('#V-Login button[type=submit]:visible')).toBeDisabled();
		await login.page.keyboard.press('Tab');
		await expect(login.page.locator('.login-factor-mode-switch')).toBeFocused();
		await login.page.keyboard.press('Tab');
		await expect(login.page.locator('#V-Login .login-back')).toBeFocused();
		await login.page.keyboard.press('Shift+Tab');
		await expect(login.page.locator('.login-factor-mode-switch')).toBeFocused();
		await login.page.keyboard.press('Shift+Tab');
		await expect(login.page.locator('#login-factor-code')).toBeFocused();
	});
});
