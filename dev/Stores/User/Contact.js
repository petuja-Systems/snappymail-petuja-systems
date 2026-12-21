import ko from 'ko';
import { SettingsGet } from 'Common/Globals';
import { koComputable, addObservablesTo, koArrayWithDestroy } from 'External/ko';
import Remote from 'Remote/User/Fetch';
import { Notifications } from 'Common/Enums';
import { i18n } from 'Common/Translator';

export const ContactUserStore = koArrayWithDestroy();

ContactUserStore.loading = ko.observable(false).extend({ debounce: 200 });
ContactUserStore.importing = ko.observable(false).extend({ debounce: 200 });
ContactUserStore.syncing = ko.observable(false).extend({ debounce: 200 });

addObservablesTo(ContactUserStore, {
	allowSync: false, // Admin setting
	syncMode: 0,
	syncUrl: '',
	syncUser: '',
	syncPass: ''
});

// Also used by Selector
ContactUserStore.hasChecked = koComputable(
	// Issue: not all are observed?
	() => !!ContactUserStore.find(item => item.checked())
);

let warnedBook, warnedHeld;

/**
 * @param {Function} fResultFunc
 * @param {string} [confirmation]
 * @returns {void}
 */
ContactUserStore.sync = (fResultFunc, confirmation = '') => {
	if (ContactUserStore.syncMode()
	 && !ContactUserStore.importing()
	 && !ContactUserStore.syncing()
	) {
		ContactUserStore.syncing(true);
		let notice;
		Remote.streamPerLine(line => {
			try {
				line = JSON.parse(line);
				notice = line.ContactsSyncNotice || notice;
				if ('ContactsSync' === line.Action) {
					ContactUserStore.syncing(false);
					if (notice?.blocked) {
						const target = '\n\n' + notice.target + '\n' + notice.user;
						if (fResultFunc && !confirmation && confirm(i18n('CONTACTS/SYNC_REBIND') + target)) {
							ContactUserStore.sync(fResultFunc, notice.challenge);
							return;
						}
						if (confirmation || (!fResultFunc && warnedBook !== notice.challenge)) {
							alert(i18n('CONTACTS/SYNC_BLOCKED') + target);
						}
						warnedBook = notice.challenge;
						fResultFunc?.(line.code, line, true);
						return;
					}
					warnedBook = null;
					fResultFunc?.(line.code, line);
					if (notice?.rebound) {
						alert(i18n('CONTACTS/SYNC_REBOUND'));
						return;
					}
					// The timed sync repeats every few minutes: mention waiting changes once
					const held = notice?.heldBack && (fResultFunc || !warnedHeld);
					warnedHeld = !!notice?.heldBack;
					// Shown here, as the timed sync has no caller that could
					const texts = [
						notice?.keptBoth && i18n('CONTACTS/SYNC_KEPT_BOTH'),
						notice?.deletionSkipped && i18n('CONTACTS/SYNC_DELETE_SKIPPED'),
						held && i18n('CONTACTS/SYNC_EMPTY')
					].filter(Boolean);
					texts.length && alert(texts.join('\n\n'));
				}
			} catch (e) {
				ContactUserStore.syncing(false);
				console.error(e);
				fResultFunc?.(Notifications.UnknownError);
			}
		}, '', {Action: 'ContactsSync', ConfirmBook: confirmation});
	}
};

ContactUserStore.init = () => {
	let config = SettingsGet('ContactsSync');
	ContactUserStore.allowSync(!!config);
	if (config) {
		ContactUserStore.syncMode(config.Mode);
		ContactUserStore.syncUrl(config.Url);
		ContactUserStore.syncUser(config.User);
		ContactUserStore.syncPass(config.Password);
		setTimeout(ContactUserStore.sync, 10000);
		setInterval(ContactUserStore.sync, config.Interval * 60000 + 5000);
	}
};
