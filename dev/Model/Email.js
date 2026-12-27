import { encodeHtml } from 'Common/Html';

import { AbstractModel } from 'Knoin/AbstractModel';

'use strict';

const
	// Any other address could be read as something else without brackets
	plain = /^[^\s,;:()<>"\\?@]+@[^\s,;:()<>"\\?@]+$/,

	// A quote or bracket must not end a name or address, what follows would become another recipient
	brackets = email => '<' + email.replace(/[<>]/g, '') + '>',
	// What the server accepts as recipient, see SmtpClient::validPath()
	// eslint-disable-next-line max-len, no-control-regex
	path = /^(?:"(?:[^"\\\x00-\x1f\x7f]|\\[\x20-\x7e])*"|[^\x00-\x20\x7f"(),:;<>@[\\\]]+)@(?:[^\x00-\x20\x7f"(),:;<>@[\\\]]+|\[[^\x00-\x20\x7f[\\\]]+\])$/,

	mailbox = (name, email) => '"' + name.replace(/["\\]/g, '\\$&') + '" ' + brackets(email);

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
	 * @returns {boolean}
	 */
	canReceive() {
		return path.test(this.email) || 'postmaster' === this.email.toLowerCase();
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
			? (name
				? (friendlyView ? name : mailbox(name, email))
				: (friendlyView || plain.test(email) ? email : brackets(email)))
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
				// An address with a question mark or comma must not add fields or recipients
				'<a href="mailto:' + encodeURIComponent(plain.test(email) ? email : brackets(email)).replace(/%40/g, '@')
				+ (name ? '?to=' + encodeURIComponent(mailbox(name, email)) : '')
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
