const
	// A link over these limits is rejected as a whole. It could freeze the composer,
	// and a truncated message must not look like a complete one.
	maxLength = 32768,
	maxRecipients = 500,

	// Malformed sequences stay as they are
	decode = value => value.replace(/(?:%[89a-f][\da-f])+|%[\da-f]{2}/gi, part => {
		try {
			return decodeURIComponent(part);
		} catch (e) {
			return part;
		}
	}),

	headerText = value => value.replace(/[\p{Cc}\u2028\u2029]+/gu, ' ').trim(),

	bodyText = value => value.replace(/\r\n?/g, '\n').replace(/(?![\t\n])\p{Cc}/gu, ''),

	// Everything that addressparser() or the server could read as something else than one address
	noAddress = /^[^@]*$|^@|@$|@.*@|[\s\p{Cc}\p{Bidi_C}<>()[\]\\,;:"]|=\?/u;

/**
 * https://datatracker.ietf.org/doc/html/rfc6068
 * '+' is literal, and an unescaped '?' or '#' belongs to the value.
 * All fields besides the returned ones are ignored.
 *
 * @param {string} uri
 * @returns {?{to: string, cc: string, bcc: string, subject: string, body: string}} plain text
 */
export function parseMailto(uri) {
	const match = maxLength < uri?.length ? null : /^mailto:([^?]*)\??(.*)$/is.exec(uri);
	if (!match) {
		return null;
	}

	const fields = new Map(['to', 'cc', 'bcc', 'subject', 'body'].map(name => [name, []])),
		addresses = name => fields.get(name).map(headerText).filter(value => value).join(', '),
		first = name => fields.get(name)[0] || '';

	fields.get('to').push(decode(match[1]));
	match[2].split('&').forEach(field => {
		const pair = /^([^=]*)=(.*)$/s.exec(field);
		pair && fields.get(decode(pair[1]).toLowerCase())?.push(decode(pair[2]));
	});

	const to = addresses('to'), cc = addresses('cc'), bcc = addresses('bcc');
	// ':' starts a group
	return maxRecipients < [to, cc, bcc].filter(value => value).join().split(/[,;:]/).length
		? null
		: { to, cc, bcc, subject: headerText(first('subject')), body: bodyText(first('body')) };
}

/**
 * The composer shows the name of a recipient instead of the address, and the server takes an
 * address inside a name for another recipient. RFC 6068 knows addresses only, so a link from
 * outside loses all names, a link in a message loses those with address syntax.
 *
 * @param {Array<{email: string, name: string}>} recipients
 * @param {boolean=} external = false
 * @returns {Array}
 */
export function safeRecipients(recipients, external) {
	return recipients.filter(item => {
		if (external || /[<>@"\\]|=\?/.test(item.name)) {
			item.name = '';
		}
		return !noAddress.test(item.email);
	});
}
