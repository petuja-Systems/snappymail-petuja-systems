import { settings } from 'Common/Links';
import { mailbox } from 'Common/Links';
import { getFolderInboxName } from 'Common/Cache';
import { i18n, translateTrigger } from 'Common/Translator';
import { AbstractViewLeft } from 'Knoin/AbstractViews';

export class SettingsMenuUserView extends AbstractViewLeft {
	/**
	 * @param {Object} screen
	 */
	constructor(screen) {
		super();

		this.menu = screen.menu;
	}

	link(route) {
		return settings(route);
	}

	linkTitle(label) {
		// Re-evaluates on language change; the collapsed rail shows only icons.
		translateTrigger();
		return i18n(label);
	}

	backToInbox() {
		hasher.setHash(mailbox(getFolderInboxName()));
	}
}
