import { addObservablesTo } from 'External/ko';
import { GnuPGUserStore } from 'Stores/User/GnuPG';
import { PgpUserStore } from 'Stores/User/Pgp';

import { AbstractViewPopup } from 'Knoin/AbstractViews';

import Remote from 'Remote/User/Fetch';
import { i18n } from 'Common/Translator';

export class OpenPgpImportPopupView extends AbstractViewPopup {
	constructor() {
		super('OpenPgpImport');

		addObservablesTo(this, {
			search: '',

			key: '',
			keyError: false,
			keyErrorMessage: '',

			saveGnuPG: true,
			saveServer: true
		});

		this.canGnuPG = GnuPGUserStore.isSupported();

		this.key.subscribe(() => {
			this.keyError(false);
			this.keyErrorMessage('');
		});
	}

	searchPGP() {
		this.key(i18n('SUGGESTIONS/SEARCHING_DESC'));
		// The server asks, so the key server does not see the address of this device
		Remote.request('PgpSearchKey',
			(iError, oData) => {
				this.key(iError ? '' : oData.Result || '');
				if (!this.key()) {
					this.keyErrorMessage(i18n('CRYPTO/NO_PUBLIC_KEY'));
					this.keyError(true);
				}
			}, {
				query: this.search()
			}
		);
	}

	async submitForm() {
		const text = this.key().replace(/\r+/g, '').replace(/\n{3,}/g, '\n\n'),
			keys = text.match(
				/-{3,6}BEGIN\sPGP\s(PRIVATE|PUBLIC)\sKEY\sBLOCK-{3,6}[\s\S]+?-{3,6}END\sPGP\s\1\sKEY\sBLOCK-{3,6}/gi
			) || [],
			gnuPG = this.saveGnuPG() && GnuPGUserStore.isSupported(),
			errors = keys.length ? [] : [i18n('OPENPGP/IMPORT_FAILED')],
			failed = [];

		for (const key of keys) {
			const error = await PgpUserStore.importKey(key, gnuPG, this.saveServer());
			if (error) {
				failed.push(key);
				errors.includes(error) || errors.push(error);
			}
		}

		if (errors.length) {
			// Leave only what is still to do
			failed.length && this.key(failed.join('\n\n'));
			this.keyErrorMessage(errors.join('\n'));
			this.keyError(true);
		} else {
			this.close();
		}
	}

	onShow(key) {
		this.key(key || '');
		this.keyError(false);
		this.keyErrorMessage('');
	}
}
