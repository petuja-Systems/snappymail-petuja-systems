import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { test as base, expect } from '@playwright/test';
import { fixtureStaticBase, fixtureStaticFile, indexFixture } from './login-fixture.mjs';

const origin = 'http://127.0.0.1:8791';

const emptyFolder = (name, role) => ({
	'@Object': 'Object/Folder', name, fullName: name, delimiter: '/',
	attributes: ['\\subscribed'], metadata: {}, uidNext: 1, totalEmails: 0,
	unreadEmails: 0, id: '', size: 0, role, etag: 'synthetic-' + role
});

const emptyFolders = {
	'@Object': 'Collection/FolderCollection',
	'@Collection': [emptyFolder('INBOX', 'inbox')],
	quotaUsage: null, quotaLimit: null, namespace: '', namespaces: null, capabilities: []
};

const defaultAppData = ({ forcedTwoFactor = false, language = 'en', checkMailInterval = 60, minRefreshInterval = 5, appearance = 'light', contactsAllowed = true, capabilities = {}, title = 'petuja.email' } = {}) => ({
	Auth: true,
	title,
	language,
	clientLanguage: language,
	hourCycle: 'h23',
	loadingDescription: 'petuja.email',
	StaticLibsJs: fixtureStaticBase + 'js/min/libs.min.js',
	Email: 'demo@example.test',
	mainEmail: 'demo@example.test',
	accountHash: 'synthetic-account-hash',
	contactsAllowed,
	Appearance: appearance,
	ViewHTML: true,
	ViewImages: 'ask',
	ViewImagesWhitelist: '',
	Layout: 1,
	MessagesPerPage: 25,
	MessageReadDelay: 2,
	AutoLogout: 30,
	keyPassForget: 15,
	AllowDraftAutosave: false,
	pgpSign: false,
	pgpEncrypt: false,
	ContactsAutosave: false,
	CheckMailInterval: checkMailInterval,
	minRefreshInterval,
	RequireTwoFactor: forcedTwoFactor,
	SetupTwoFactor: forcedTwoFactor,
	Capa: capabilities,
	System: {
		languages: ['en'], version: '0.0.0', webVersionPath: '/', webStaticPath: fixtureStaticBase, token: 'synthetic-ui-token',
		folderSpecLimit: 50, allowAppendMessage: false, attachmentsActions: []
	}
});

const fixtureContact = (id = 1) => ({
	'@Object': 'Object/Contact', id, readOnly: false,
	jCard: ['vcard', [
		['version', {}, 'text', '4.0'],
		['n', {}, 'text', ['Doe', 'Rae', '', '', '']],
		['fn', {}, 'text', 'Rae Doe'],
		['email', { type: 'work' }, 'text', 'rae@example.test']
	]]
});

const firefoxNavigationErrorGraceMs = 100;

function firefoxNavigationErrorDelta(error, browserName) {
	if ('firefox' !== browserName || 'console' !== error.source
		|| '[JavaScript Error: "InvalidStateError: Navigated away from page"]' !== error.text
		|| '' !== error.location?.url || 0 !== error.location?.lineNumber) {
		return null;
	}
	const errorTime = Date.parse(error.at), deltas = error.recentMainFrameNavigations
		.map(navigation => Math.abs(errorTime - Date.parse(navigation.at)))
		.filter(Number.isFinite);
	if (!deltas.length) return null;
	const nearestDelta = Math.min(...deltas);
	return nearestDelta <= firefoxNavigationErrorGraceMs ? nearestDelta : null;
}

export const test = base.extend({
	authenticated: async ({ page, browserName }, use, testInfo) => {
		const consoleErrors = [], unexpectedRequests = [], unexpectedActions = [], actions = [], searches = [], settingUpdates = [], appearanceUpdates = [];
		const mainFrameNavigations = [];
		let appData, contacts, identities, failNextContacts = false, twoFactorState = 'missing';
		page.on('framenavigated', frame => {
			if (frame === page.mainFrame()) {
				mainFrameNavigations.push({ at: new Date().toISOString(), url: frame.url() });
			}
		});
		page.on('pageerror', error => consoleErrors.push({
			source: 'pageerror', name: error.name, text: error.message,
			pageUrl: page.url(), at: new Date().toISOString(),
			recentMainFrameNavigations: mainFrameNavigations.slice(-3)
		}));
		page.on('console', message => {
			if ('error' === message.type()) {
				const error = {
					source: 'console', type: message.type(), text: message.text(),
					location: message.location(), pageUrl: page.url(), at: new Date().toISOString(),
					recentMainFrameNavigations: mainFrameNavigations.slice(-3)
				};
				// Keep Gecko's line-zero teardown diagnostic in artifacts; exclude only this exact message when tightly correlated with navigation.
				const navigationDeltaMs = firefoxNavigationErrorDelta(error, browserName);
				consoleErrors.push({
					...error,
					classification: null === navigationDeltaMs ? 'unexpected' : 'firefox-navigation-lifecycle',
					...(null === navigationDeltaMs ? {} : { navigationDeltaMs })
				});
			}
		});
		await page.addInitScript(() => {
			window.__authenticatedFixtureAlerts = [];
			window.alert = message => window.__authenticatedFixtureAlerts.push(String(message));
		});

		const fixture = {
			page,
			actions,
			searches,
			settingUpdates,
			appearanceUpdates,
			async open({ forcedTwoFactor = false, initialContacts = [], additionalIdentities = [], language = 'en', checkMailInterval = 60, minRefreshInterval = 5, appearance = 'light', contactsAllowed = true, capabilities = {}, title = 'petuja.email', url: startUrl = '/', signedIn = true, editorDefaultType, identitiesDelay = 0, systemFolders = {}, folderCapabilities, settings = {} } = {}) {
				appData = defaultAppData({ forcedTwoFactor, language, checkMailInterval, minRefreshInterval, appearance, contactsAllowed, capabilities, title });
				appData.Auth = signedIn;
				Object.assign(appData, settings);
				appData.EditorDefaultType = editorDefaultType;
				contacts = structuredClone(initialContacts);
				identities = structuredClone(additionalIdentities);
				twoFactorState = forcedTwoFactor ? 'disabled' : 'missing';
				await page.route('**/*', async route => {
					const request = route.request(), url = new URL(request.url());
					if (url.origin !== origin) {
						unexpectedRequests.push(url.origin);
						return route.abort();
					}
					if ('/' === url.pathname && (!url.search || /^\?mailto(&|$)/.test(url.search))) {
						return route.fulfill({ contentType: 'text/html', body: await indexFixture(language, false) });
					}
					if ('/' === url.pathname && /^\?\/AppData\//.test(url.search)) {
						return route.fulfill({ json: appData });
					}
					if ('/' === url.pathname && url.search.startsWith('?/Json')) {
						// Message lists with a known ETag are requested by GET with encoded parameters
						const listQuery = /^\?\/Json\/.*\/MessageList\/.*\/([\w-]+)$/.exec(decodeURIComponent(url.search)),
							data = listQuery
								? { Action: 'MessageList', ...JSON.parse(Buffer.from(listQuery[1], 'base64url').toString()) }
								: request.postDataJSON(),
							action = data.Action;
						actions.push(action);
						if ('MessageList' === action) searches.push(data.search);
						if ('SettingsUpdate' === action && Object.hasOwn(data, 'CheckMailInterval')) {
							settingUpdates.push(data.CheckMailInterval);
							appData.CheckMailInterval = data.CheckMailInterval;
						}
						if ('SettingsUpdate' === action && Object.hasOwn(data, 'Appearance')) {
							appearanceUpdates.push(data.Appearance);
							appData.Appearance = data.Appearance;
						}
						if ('Contacts' === action && failNextContacts) {
							failNextContacts = false;
							return route.fulfill({ json: { Action: action, Result: false, code: 999, message: 'Synthetic contacts failure' } });
						}
						let result;
						switch (action) {
							case 'TwoFactorLoginBegin': appData.Auth = true; result = appData; break;
							case 'Logout': appData.Auth = false; result = true; break;
							case 'Folders': result = { ...emptyFolders, ...(folderCapabilities ? { capabilities: folderCapabilities } : {}), '@Collection': [...emptyFolders['@Collection'],
								...Object.entries(systemFolders).map(([role, name]) => emptyFolder(name, role))] }; break;
							case 'AccountsAndIdentities': await new Promise(resolve => setTimeout(resolve, identitiesDelay)); result = {
								Accounts: [], Identities: [{
									'@Object': 'Object/Identity', id: '', label: '', email: 'demo@example.test',
									name: 'Demo User', replyTo: '', bcc: '', signature: '',
									signatureInsertBefore: false, sentFolder: '', pgpEncrypt: false,
									pgpSign: false, smimeKey: '', smimeCertificate: '', exists: true
								}, ...identities]
							}; break;
							case 'MessageList': result = {
								'@Object': 'Collection/MessageCollection', '@Collection': [], totalEmails: 0,
								totalThreads: null, threadUid: 0, newMessages: [], offset: 0,
								limit: 25, search: data.search || '', sort: '', limited: false,
								folder: { name: 'INBOX', uidNext: 1, etag: 'synthetic-inbox' }
							}; break;
							case 'SMimeGetCertificates': result = []; break;
							case 'GetPGPKeys': result = []; break;
							case 'GnupgGetKeys': result = { public: [], private: [] }; break;
							case 'FolderInformation': result = {
								name: 'INBOX', uidNext: 1, totalEmails: 0, unreadEmails: 0,
								etag: 'synthetic-inbox', newMessages: []
							}; break;
							case 'FolderInformationMultiply': result = []; break;
							case 'SystemFoldersUpdate': result = true; break;
							case 'AppDelayStart': result = true; break;
							case 'SettingsUpdate': result = true; break;
							case 'TwoFactorState': result = { Status: twoFactorState }; break;
							case 'TwoFactorSetup':
								twoFactorState = 'disabled';
								result = {
									Secret: 'SYNTHETIC-SECRET', QRCode: 'SYNTHETIC-QR-CODE',
									BackupCodes: 'SYNTHETIC-RECOVERY-CODE'
								};
								break;
							case 'Contacts': result = {
								Offset: data.Offset || 0, Limit: data.Limit || 50,
								Count: contacts.length, Search: data.Search || '', List: structuredClone(contacts)
							}; break;
							case 'ContactSave': {
								const saved = {
									'@Object': 'Object/Contact', id: 2, readOnly: false,
									jCard: JSON.parse(data.jCard)
								};
								contacts = [saved];
								result = { ResultID: saved.id, Result: true };
								break;
							}
							case 'ContactsDelete': contacts = []; result = true; break;
							default:
								unexpectedActions.push(action);
								result = false;
						}
						return route.fulfill({ json: { Action: action, Result: result } });
					}
					const file = fixtureStaticFile(url.pathname);
					if (file) {
						try { return await route.fulfill({ path: file }); } catch {}
					}
					unexpectedRequests.push(url.pathname);
					return route.fulfill({ status: 404, body: 'Fixture resource missing' });
				});
				await page.goto(origin + startUrl);
				if (!signedIn) {
					await expect(page.locator('#login-email')).toBeVisible();
				} else if (forcedTwoFactor) {
					await expect(page.locator('#V-Settings-Security')).toBeVisible();
				} else {
					await expect(page.locator('#V-MailFolderList')).toBeHidden();
					await expect(page.locator('#V-MailMessageList')).toBeVisible();
					await expect(page.locator('#V-MailMessageList .toggleLeft')).toBeVisible();
				}
			},
			async openFolderNavigation() {
				await page.locator('#V-MailMessageList .toggleLeft').click();
				await expect(page.locator('#V-MailFolderList')).toBeVisible();
			},
			failNextContactsRequest() { failNextContacts = true; }
		};

		try {
			await use(fixture);
			expect(consoleErrors.filter(error => 'firefox-navigation-lifecycle' !== error.classification), 'Browser runtime errors').toEqual([]);
			expect(unexpectedRequests, 'Unmocked or external requests').toEqual([]);
			expect(unexpectedActions, 'Unmocked application actions').toEqual([]);
		} finally {
			const diagnostics = testInfo.outputPath('authenticated-ui-network.json');
			await mkdir(path.dirname(diagnostics), { recursive: true });
			await writeFile(diagnostics, JSON.stringify({
				browserName, browserVersion: page.context().browser().version(),
				viewport: page.viewportSize(), actions, consoleErrors, mainFrameNavigations,
				unexpectedActions, unexpectedRequests
			}, null, 2));
			await testInfo.attach('authenticated-ui-network', { path: diagnostics, contentType: 'application/json' });
		}
	}
});

export { expect, fixtureContact };
