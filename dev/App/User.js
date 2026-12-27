import 'External/User/ko';

import { SMAudio } from 'Common/Audio';
import { mailToHelper, setLayoutResizer, dropdownsDetectVisibility, loadAccountsAndIdentities } from 'Common/UtilsUser';

import { Notifications } from 'Common/Enums';
import {
	FolderType,
	ClientSideKeyNameFolderListSize
} from 'Common/EnumsUser';

import {
	doc,
	createElement,
	elementById,
	$htmlCL,
	Settings,
	SettingsGet,
	leftPanelDisabled,
	addEventsListener,
	addShortcut
} from 'Common/Globals';

import { UNUSED_OPTION_VALUE } from 'Common/Consts';

import {
	getFolderInboxName,
	getFolderFromCacheList
} from 'Common/Cache';

import { i18n, reloadTime, getErrorMessage, getNotification } from 'Common/Translator';

import { SettingsUserStore } from 'Stores/User/Settings';
import { NotificationUserStore } from 'Stores/User/Notification';
import { AccountUserStore } from 'Stores/User/Account';
import { IdentityUserStore } from 'Stores/User/Identity';
import { ContactUserStore } from 'Stores/User/Contact';
import { FolderUserStore } from 'Stores/User/Folder';
import { PgpUserStore } from 'Stores/User/Pgp';
import { SMimeUserStore } from 'Stores/User/SMime';
import { MessagelistUserStore } from 'Stores/User/Messagelist';
import { ThemeStore, initResponsiveState } from 'Stores/Theme';
import { clearAppearance, initAppearance } from 'Stores/Appearance';
import { LanguageStore } from 'Stores/Language';
import { MessageUserStore } from 'Stores/User/Message';

import Remote from 'Remote/User/Fetch';

import { LoginUserScreen } from 'Screen/User/Login';
import { MailBoxUserScreen } from 'Screen/User/MailBox';
import { SettingsUserScreen } from 'Screen/User/Settings';

import { startScreens, showScreenPopup, arePopupsVisible } from 'Knoin/Knoin';

import { AbstractApp } from 'App/Abstract';

import { ComposePopupView } from 'View/Popup/Compose';
import { FolderSystemPopupView } from 'View/Popup/FolderSystem';
import { AskPopupView } from 'View/Popup/Ask';

import {
	folderInformation,
	folderInformationMultiply,
	setRefreshFoldersInterval
} from 'Common/Folders';
import { loadFolders } from 'Model/FolderCollection';
import { startForcedEnrollmentRouting } from 'App/ForcedEnrollmentRouting.mjs';

export class AppUser extends AbstractApp {
	constructor() {
		super(Remote);

		// An old page keeps working only partly after an update, but a draft must not get lost
		let asked = false;
		setInterval(() => asked || Remote.request('Version', (iError, data) => {
			if (iError && false === data?.Result && !data.code) {
				if (!SettingsGet('Auth')) {
					location.reload();
				} else if (!arePopupsVisible()) {
					asked = true;
					showScreenPopup(AskPopupView, [i18n('GLOBAL/NEW_VERSION'), () => location.reload(), null, false]);
				}
			}
		}, {
			version: Settings.app('version'),
			product: Settings.app('petujaEmailVersion') || ''
		}), 3600000); // 60m

		addEventsListener(doc, ['keydown','keyup'], (ev=>$htmlCL.toggle('rl-ctrl-key-pressed', ev.ctrlKey)).debounce(500));

		addShortcut('escape,enter', '', dropdownsDetectVisibility);
		addEventListener('click', dropdownsDetectVisibility);

		this.folderList = FolderUserStore.folderList;
		this.messageList = MessagelistUserStore;

		this.ask = AskPopupView;

		this.loadAccountsAndIdentities = loadAccountsAndIdentities;
	}

	/**
	 * @param {number} iFolderType
	 * @param {string} sFromFolderFullName
	 * @param {Set} oUids
	 * @param {boolean=} bDelete = false
	 */
	moveMessagesToFolderType(iFolderType, sFromFolderFullName, oUids, bDelete) {
		let oMoveFolder = null,
			nSetSystemFoldersNotification = 0;

		switch (iFolderType) {
			case FolderType.Junk:
				oMoveFolder = getFolderFromCacheList(FolderUserStore.spamFolder());
				nSetSystemFoldersNotification = iFolderType;
				bDelete = bDelete || UNUSED_OPTION_VALUE === FolderUserStore.spamFolder();
				break;
			case FolderType.Inbox:
				oMoveFolder = getFolderFromCacheList(getFolderInboxName());
				break;
			case FolderType.Trash:
				oMoveFolder = getFolderFromCacheList(FolderUserStore.trashFolder());
				nSetSystemFoldersNotification = iFolderType;
				bDelete = bDelete/* || UNUSED_OPTION_VALUE === FolderUserStore.trashFolder()*/
					|| sFromFolderFullName === FolderUserStore.spamFolder()
					|| sFromFolderFullName === FolderUserStore.trashFolder();
				break;
			case FolderType.Archive:
				oMoveFolder = getFolderFromCacheList(FolderUserStore.archiveFolder());
				nSetSystemFoldersNotification = iFolderType;
				bDelete = bDelete || UNUSED_OPTION_VALUE === FolderUserStore.archiveFolder();
				break;
			// no default
		}

		if (bDelete) {
			showScreenPopup(AskPopupView, [
				i18n('POPUPS_ASK/DESC_WANT_DELETE_MESSAGES'),
				() => {
					MessagelistUserStore.moveMessages(sFromFolderFullName, oUids);
				}
			]);
		} else if (oMoveFolder) {
			MessagelistUserStore.moveMessages(sFromFolderFullName, oUids, oMoveFolder.fullName);
		} else {
			showScreenPopup(FolderSystemPopupView, [nSetSystemFoldersNotification]);
		}
	}

	/**
	 * @param {string} folder
	 * @param {Array=} list = []
	 */
	folderInformation(folder, list) {
		folderInformation(folder, list);
	}

	/**
	 * Opens the composer for a link that dev/boot.js took from the URL.
	 * The composer needs an identity, so until they are loaded the link keeps waiting.
	 * It also waits while a message is being sent, because the answer closes the composer.
	 */
	openMailto() {
		if (IdentityUserStore().length && !ComposePopupView.__vm?.sending()) {
			const link = rl.takeMailto();
			try {
				// Another question must not be replaced
				AskPopupView.hidden() && mailToHelper(link, true);
			} catch (e) {
				console.error(e);
			}
		}
	}

	/**
	 * The session is still good, only the mail server or the storage does not answer
	 */
	showUnavailable(error) {
		const div = elementById('rl-loading-error'),
			logout = createElement('a', {href: '#'});
		console.error(error);
		logout.textContent = i18n('GLOBAL/LOGOUT');
		logout.addEventListener('click', event => {
			event.preventDefault();
			this.logout();
		});
		div.replaceChildren(i18n('GLOBAL/MAILBOX_UNAVAILABLE'), createElement('br'),
			getErrorMessage(error?.code, error), createElement('br'),
			elementById('rl-loading-error-reload'), ' ', logout);
		elementById('rl-loading').hidden = true;
		elementById('rl-content').hidden = true;
		div.hidden = false;
	}

	hasUnsentMessage() {
		return ComposePopupView.__vm?.isEmptyForm() === false;
	}

	sessionEnded() {
		// The sign-in page says it again
		sessionStorage.setItem('sessionEnded', 1);
		if (this.hasUnsentMessage() && !this.sessionEndShown) {
			this.sessionEndShown = true;
			alert(i18n('COMPOSE/SESSION_ENDED'));
		}
	}

	logout() {
		rl.takeMailto();
		Remote.request('Logout', (iError, data) =>
			iError ? alert(getErrorMessage(iError, data))
				: rl.logoutReload(Settings.app('customLogoutLink'))
		);
	}

	bootstart() {
		this.syncAppearance();
		super.bootstart();

		addEventListener('beforeunload', event => {
			if (arePopupsVisible() || (!SettingsUserStore.usePreviewPane() && MessageUserStore.message())) {
				event.preventDefault();
				return event.returnValue = i18n('POPUPS_ASK/EXIT_ARE_YOU_SURE');
			}
		}, {capture: true});
	}

	refresh() {
		this.syncAppearance();
		initResponsiveState();
		LanguageStore.language(SettingsGet('language'));
		LanguageStore.hourCycle(SettingsGet('hourCycle'));
		this.start();
	}

	syncAppearance() {
		if (SettingsGet('Auth') && !SettingsGet('SetupTwoFactor')) {
			initAppearance(SettingsGet('Appearance'));
		} else {
			clearAppearance();
		}
	}

	start() {
		const problem = SettingsGet('authProblem');
		if (Notifications.RequestAborted === problem && !sessionStorage.getItem('authRetry')) {
			// Another tab got the new "Remember me" token, this one uses it after a reload
			sessionStorage.setItem('authRetry', 1);
			location.reload();
			return;
		}
		sessionStorage.removeItem('authRetry');
		if (SettingsGet('Auth')) {
			sessionStorage.removeItem('sessionEnded');
			if (startForcedEnrollmentRouting(SettingsGet('SetupTwoFactor'), {
				location: document.location,
				addEventListener,
				startSecurityScreen: () => {
					AccountUserStore.email(SettingsGet('Email'));
					startScreens([SettingsUserScreen]);
				}
			})) {
				return;
			}

			rl.setTitle(i18n('GLOBAL/LOADING'));

			SMAudio.notifications(!!SettingsGet('SoundNotification'));
			NotificationUserStore.enabled(!!SettingsGet('DesktopNotifications'));

			AccountUserStore.email(SettingsGet('Email'));

			SettingsUserStore.init();
			ContactUserStore.init();

			loadFolders((success, error) => {
				try {
					if (success) {
						startScreens([
							MailBoxUserScreen,
							SettingsUserScreen
						]);

						setRefreshFoldersInterval(SettingsGet('CheckMailInterval'));

						loadAccountsAndIdentities(() => this.openMailto());

						setTimeout(() => {
							const cF = FolderUserStore.currentFolderFullName();
							getFolderInboxName() === cF || folderInformation(cF);
							FolderUserStore.hasCapability('LIST-STATUS') || folderInformationMultiply(true);
						}, 1000);

						setTimeout(() => Remote.request('AppDelayStart'), 35000);

						// add pointermove ?
						addEventsListener(doc, ['touchstart','mousemove','keydown'], SettingsUserStore.delayLogout, {passive:true});
						SettingsUserStore.delayLogout();

						// initLeftSideLayoutResizer
						setTimeout(() => {
							const left = elementById('rl-left'),
								fToggle = () =>
									setLayoutResizer(left, ClientSideKeyNameFolderListSize,
										(ThemeStore.isMobile() || leftPanelDisabled()) ? 0 : 'Width');
							if (left) {
								fToggle();
								leftPanelDisabled.subscribe(fToggle);
							}
						}, 1);

						setInterval(reloadTime, 60000);

						PgpUserStore.init();
						SMimeUserStore.loadCertificates();
					} else if ([Notifications.AuthError, Notifications.InvalidToken].includes(error?.code)) {
						this.logout();
						alert(getErrorMessage(0, error))
					} else {
						this.showUnavailable(error);
					}
				} catch (e) {
					console.error(e);
				}
			});
		} else {
			if (sessionStorage.getItem('sessionEnded')) {
				sessionStorage.removeItem('sessionEnded');
				SettingsGet('AdditionalLoginError')
					|| Settings.set('AdditionalLoginError', getNotification(Notifications.InvalidToken));
			}
			startScreens([LoginUserScreen]);
		}
	}

	showMessageComposer(params = [])
	{
		showScreenPopup(ComposePopupView, params);
	}
}

AskPopupView.password = function(sAskDesc, btnText, ask) {
	return new Promise(resolve => {
		this.showModal([
			sAskDesc,
			view => resolve({
				password:view.passphrase(),
				username:/*ask & 2 ? */view.username(),
				remember:/*ask & 4 ? */view.remember()
			}),
			() => resolve(null),
			true,
			ask || 1,
			btnText
		]);
	});
};

AskPopupView.cryptkey = () => new Promise(resolve => {
	const fn = () => AskPopupView.showModal([
		i18n('CRYPTO/ASK_CRYPTKEY_PASS'),
		view => {
			let pass = view.passphrase();
			if (pass) {
				Remote.post('ResealCryptKey', null, {
					passphrase: pass
				}).then(response => {
					resolve(response?.Result);
				}).catch(e => {
					if (111 === e.code) {
						fn();
					} else {
						console.error(e);
						resolve(null);
					}
				});
			} else {
				resolve(null);
			}
		},
		() => resolve(null),
		true,
		1,
		i18n('CRYPTO/DECRYPT')
	]);
	fn();
});
