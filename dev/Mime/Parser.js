import { decodeEncodedWords, BDecode, QPDecode, decodeText } from 'Mime/Encoding';
import { addressparser } from 'Mime/Address';

// These can have parameters, all other headers can contain any text
const structured = /^content-(type|disposition|transfer-encoding)$/,

	/**
	 * https://datatracker.ietf.org/doc/html/rfc2231
	 * filename*=utf-8''a%20b.txt or filename*0="a "; filename*1="b.txt"
	 */
	joinParams = params => {
		const names = {};
		Object.entries(params).forEach(([key, value]) => {
			const match = key.match(/^([^*]+)\*(?:(\d{1,2})(\*)?)?$/);
			if (match) {
				names[match[1]] = names[match[1]] || [];
				names[match[1]][match[2] || 0] = [value, !match[2] || match[3]];
			}
		});
		Object.entries(names).forEach(([name, parts]) => {
			let charset;
			const data = parts.map(([value, encoded], index) => {
				if (!encoded) {
					return unescape(encodeURIComponent(value));
				}
				const start = !index && value.match(/^([^']*)'[^']*'(.*)$/);
				if (start) {
					charset = start[1];
					value = start[2];
				}
				return value.replace(/%([0-9A-F]{2})/gi, (m, hex) => String.fromCharCode(parseInt(hex, 16)));
			}).join('');
			params[name] = decodeText(charset, data);
		});
		return params;
	};

/**
 * @param string text As a byte string, because each part has its own charset
 */
export function ParseMime(text)
{
	class MimePart
	{
/*
		constructor() {
			this.id = 0;
			this.start = 0;
			this.end = 0;
			this.parts = [];
			this.bodyStart = 0;
			this.bodyEnd = 0;
			this.boundary = '';
			this.bodyText = '';
			// https://datatracker.ietf.org/doc/html/rfc2822#section-3.6
			// https://datatracker.ietf.org/doc/html/rfc4021
			this.headers = {
				// Required
				date = null,
				from = [], // mailbox-list
				// Optional
				sender          = [], // mailbox MUST occur with multi-address
				'reply-to'      = [], // address-list
				to              = [], // address-list
				cc              = [], // address-list
				bcc             = [], // address-list
				'message-id'    = '', // msg-id SHOULD be present
				'in-reply-to'   = '', // 1*msg-id SHOULD occur in some replies
				references      = '', // 1*msg-id SHOULD occur in some replies
				subject         = '', // unstructured
				// Optional unlimited
				comments        = [], // unstructured
				keywords        = [], // phrase *("," phrase)
				// https://datatracker.ietf.org/doc/html/rfc2822#section-3.6.6
				'resent-date'   = [],
				'resent-from'   = [],
				'resent-sender' = [],
				'resent-to'     = [],
				'resent-cc'     = [],
				'resent-bcc'    = [],
				'resent-msg-id' = [],
				// https://datatracker.ietf.org/doc/html/rfc2822#section-3.6.7
				trace           = [],
				'return-path'   = '', // angle-addr
				received        = [],
				// optional others outside RFC2822
				'mime-version'              = '', // RFC2045
				'content-transfer-encoding' = '',
				'content-type'              = '',
				'delivered-to'              = [], // RFC9228 addr-spec
				'authentication-results'    = '', // dkim, spf, dmarc
				'dkim-signature'            = '',
				'x-rspamd-queue-id'         = '',
				'x-rspamd-action'           = '',
				'x-spamd-bar'               = '',
				'x-rspamd-server'           = '',
				'x-spamd-result'            = '',
				'x-remote-address'          = '',
				// etc.
			};
		}
*/

		header(name) {
			return this.headers?.[name];
		}

		headerValue(name) {
			return this.header(name)?.value;
		}

		get raw() {
			return text.slice(this.start, this.end);
		}

		get bodyRaw() {
			return text.slice(this.bodyStart, this.bodyEnd);
		}

		// Signed data is 7bit (RFC 3156 and RFC 8551), be tolerant to UTF-8
		get rawText() {
			return decodeText('utf-8', this.raw);
		}

		get body() {
			let body = this.bodyRaw,
				charset = this.header('content-type')?.params.charset,
				encoding = this.headerValue('content-transfer-encoding')?.toLowerCase();
			if ('quoted-printable' == encoding) {
				body = QPDecode(body);
			} else if ('base64' == encoding) {
				body = BDecode(body.replace(/\r?\n/g, ''));
			}
			return decodeText(charset, body);
		}

		get dataUrl() {
			let body = this.bodyRaw,
				encoding = this.headerValue('content-transfer-encoding')?.toLowerCase();
			if ('base64' == encoding) {
				body = body.replace(/\r?\n/g, '');
			} else {
				body = btoa('quoted-printable' == encoding ? QPDecode(body) : body);
			}
			return 'data:' + (this.headerValue('content-type') || 'application/octet-stream') + ';base64,' + body;
		}

		forEach(fn) {
			fn(this);
			this.parts.forEach(part => part.forEach(fn));
		}

		getByContentType(type) {
			if (type == (this.headerValue('content-type') || 'text/plain').toLowerCase()
			 && 'attachment' != this.headerValue('content-disposition')?.toLowerCase()) {
				return this;
			}
			let i = 0, p = this.parts, part;
			for (i; i < p.length; ++i) {
				if ((part = p[i].getByContentType(type))) {
					return part;
				}
			}
		}
	}

	// mailbox-list or address-list
	const lists = ['from','reply-to','to','cc','bcc'];

	const ParsePart = (mimePart, start_pos = 0, id = '') =>
	{
		let part = new MimePart,
			head = mimePart.match(/^[\s\S]+?\r?\n\r?\n/)?.[0],
			headers = {};
		if (id) {
			part.id = id;
			part.start = start_pos;
			part.end = start_pos + mimePart.length;
		}
		part.parts = [];

		// get headers
		if (head) {
			decodeText('utf-8', head).replace(/\r?\n[ \t]+/g, ' ').split(/\r?\n/).forEach(header => {
				let match = header.match(/^([^:]+):\s*(.+)/),
					params = {};
				if (match) {
					let field = match[1].trim().toLowerCase();
					if (structured.test(field)) {
						[...match[2].matchAll(/;\s*([^\s;=]+)\s*=\s*(?:"((?:\\.|[^"\\])*)"|([^;]*))/g)].forEach(
							([, name, quoted, value]) =>
								params[name.toLowerCase()] = quoted?.replace(/\\(.)/g, '$1') ?? value.trim()
						);
						params = joinParams(params);
						match[2] = match[2].split(';')[0];
					}
					if (lists.includes(field)) {
						match[2] = addressparser(match[2]);
					} else if ('keywords' === field) {
						match[2] = match[2].split(',').forEach(entry => decodeEncodedWords(entry.trim()));
						match[2] = (headers[field]?.value || []).concat(match[2]);
					} else {
						match[2] = decodeEncodedWords(match[2].trim());
						if ('comments' === field) {
							match[2] = (headers[field]?.value || []).push(match[2]);
						}
					}
					headers[field] = {
						value: match[2],
						params: params
					};
				}
			});

			// get body
			part.bodyStart = start_pos + head.length;
			part.bodyEnd = start_pos + mimePart.length;

			// get child parts
			let boundary = headers['content-type']?.params.boundary;
			if (boundary) {
				part.boundary = boundary;
				let regex = new RegExp('(?:^|\r?\n)--' + RegExp.escape(boundary) + '(?:--)?(?:\r?\n|$)', 'g'),
					body = mimePart.slice(head.length),
					bodies = body.split(regex),
					pos = part.bodyStart;
				[...body.matchAll(regex)].forEach(([boundary], index) => {
					if (!index) {
						// Mostly something like: "This is a multi-part message in MIME format."
						part.bodyText = bodies[0];
					}
					// Not the end?
					if ('--' != boundary.trim().slice(-2)) {
						pos += bodies[index].length + boundary.length;
						part.parts.push(ParsePart(bodies[1+index], pos, ((id ? id + '.' : '') + (1+index))));
					}
				});
			}

			part.headers = headers;
		}

		return part;
	};

	return ParsePart(text);
}
