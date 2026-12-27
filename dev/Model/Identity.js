import { AbstractModel } from 'Knoin/AbstractModel';
import { forEachObjectEntry } from 'Common/Utils';
import { EmailModel } from 'Model/Email';
import { addObservablesTo, addComputablesTo } from 'External/ko';

export class IdentityModel extends AbstractModel {
	/**
	 * @param {string} id
	 * @param {string} email
	 */
	constructor() {
		super();

		addObservablesTo(this, {
			id: '',
			label: '',
			email: '',
			name: '',

			replyTo: '',
			bcc: '',
			sentFolder: '',

			signature: '',
			signatureInsertBefore: false,

			pgpSign: false,
			pgpEncrypt: false,

			smimeKey: '',
			smimeCertificate: '',

			askDelete: false,

			exists: false
		});

		addComputablesTo(this, {
			smimeKeyEncrypted: () => this.smimeKey().includes('-----BEGIN ENCRYPTED PRIVATE KEY-----'),
			smimeKeyValid: () => /^-----BEGIN (ENCRYPTED |RSA )?PRIVATE KEY-----/.test(this.smimeKey()),
			smimeCertificateValid: () => /^-----BEGIN CERTIFICATE-----/.test(this.smimeCertificate())
		});
	}

	/**
	 * @returns {IdentityModel}
	 */
	clone() {
		const clone = new IdentityModel;
		forEachObjectEntry(this, (key, value) => ko.isObservable(value) && !ko.isComputed(value) && clone[key](value()));
		return clone;
	}

	/**
	 * @returns {string}
	 */
	formattedName() {
		const name = this.name(),
			email = this.email(),
			label = this.label();
		// Any other character could end the name when the text is read again
		return (/[^\p{L}\p{N}\s.'_-]/u.test(name)
			? new EmailModel(email, name).toLine()
			: (name ? `${name} ` : '') + `<${email}>`
		) + (label ? ` (${label})` : '');
	}
}
