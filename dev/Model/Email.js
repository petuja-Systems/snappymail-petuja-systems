import { encodeHtml } from 'Common/Html';

import { AbstractModel } from 'Knoin/AbstractModel';

'use strict';

export class EmailModel extends AbstractModel {
	/**
	 * @param {string=} email = ''
	 * @param {string=} name = ''
	 * @param {string=} dkimStatus = 'none'
	 */
	constructor(email, name, dkimStatus = 'none') {
		super();
		this.email = email || '';
		this.name = name || '';
		this.dkimStatus = dkimStatus;
		this.cleanup();
	}

	/**
	 * @static
	 * @param {FetchJsonEmail} json
	 * @returns {?EmailModel}
	 */
	static reviveFromJson(json) {
		const email = super.reviveFromJson(json);
		email?.cleanup();
		return email?.valid() ? email : null;
	}

	/**
	 * @returns {boolean}
	 */
	valid() {
		return this.name || this.email;
	}

	/**
	 * @returns {void}
	 */
	cleanup() {
		if (this.name === this.email) {
			this.name = '';
		}
	}

	/**
	 * Plain text for inputs, titles, text nodes and further encoding.
	 * @param {boolean} friendlyView = false
	 * @returns {string}
	 */
	toLine(friendlyView) {
		const name = this.name,
			email = this.email;
		return email
			? (name ? (friendlyView ? name : '"' + name + '" <' + email + '>') : email)
			: name;
	}

	/**
	 * Encoded HTML for markup sinks; every branch encodes sender data.
	 * Based on SnappyMail 3.3.1 (b13e9c319, GHSA-63mh-fhjg-6288).
	 * @param {boolean} asLink = false
	 * @param {boolean} friendly = false
	 * @returns {string}
	 */
	toHTML(asLink, friendly) {
		const name = this.name,
			email = this.email,
			nameHtml = encodeHtml(name),
			emailHtml = encodeHtml(email),
			toLink = html =>
				'<a href="mailto:' + emailHtml
				+ (name ? '?to=' + encodeURIComponent('"' + name + '" <' + email + '>') : '')
				+ '" target="_blank" tabindex="-1">'
				+ (html || emailHtml)
				+ '</a>';
		if (!email) {
			return nameHtml;
		}
		if (asLink) {
			return (friendly || !name)
				? toLink(nameHtml)
				: encodeHtml('"' + name + '" <') + toLink() + encodeHtml('>');
		}
		return name
			? (friendly ? nameHtml : encodeHtml('"' + name + '" <' + email + '>'))
			: emailHtml;
	}
}
