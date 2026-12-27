import ko from 'ko';

import { i18n } from 'Common/Translator';

import { doc, elementById, SettingsGet } from 'Common/Globals';
import { encodeHtml, plainToHtml, htmlToPlain, cleanHtml } from 'Common/Html';
import { forEachObjectEntry, b64EncodeJSONSafe } from 'Common/Utils';
import { serverRequestRaw, proxy } from 'Common/Links';
import { addObservablesTo, addComputablesTo } from 'External/ko';

import { FolderUserStore } from 'Stores/User/Folder';
import { SettingsUserStore } from 'Stores/User/Settings';

import { FileInfo, RFC822 } from 'Common/File';
import { AttachmentCollectionModel } from 'Model/AttachmentCollection';
import { EmailCollectionModel } from 'Model/EmailCollection';
import { MimeHeaderCollectionModel } from 'Model/MimeHeaderCollection';
//import { MimeHeaderAutocryptModel } from 'Model/MimeHeaderAutocrypt';
import { AbstractModel } from 'Knoin/AbstractModel';

import { LanguageStore } from 'Stores/Language';

import Remote from 'Remote/User/Fetch';

import { MimeToMessage, isSignedText } from 'Mime/Utils';

const
	// The domain itself or one below it
	isInDomain = (host, domain) => host === domain || host.endsWith('.' + domain),

	// A rule is an address, "@domain" or a domain, compared as a whole
	isAllowedSender = (rule, email) => !!email && (rule.includes('@')
		? (rule.startsWith('@') ? email.endsWith(rule) : email === rule)
		: !rule.includes('/') && isInDomain(email.split('@').pop(), rule)),

	// or a host with or without "https://" and the start of a path
	isAllowedImage = (rule, src) => {
		const [, domain, path] = rule.match(/^(?:(?:https?)?:?\/\/)?([^/]*)(\/.*)?$/);
		try {
			const url = new URL(src, location.href);
			return !!domain && !domain.includes('@')
				&& (isInDomain(url.hostname, domain) || isInDomain(url.host, domain))
				&& (url.pathname + url.search).toLowerCase().startsWith(path || '/');
		} catch {
			return false;
		}
	},

	PreviewHTML = `<html>
<head>
	<meta charset="utf-8">
	<title></title>
	<style>
html, body {
	margin: 0;
	padding: 0;
}

header {
	background: rgba(125,128,128,0.3);
	border-bottom: 1px solid #888;
}

header h1 {
	font-size: 120%;
}

header * {
	margin: 5px 0;
}

header time {
	float: right;
}

blockquote {
	border-left: 2px solid rgba(125,128,128,0.5);
	margin: 0;
	padding: 0 0 0 10px;
}

pre {
	white-space: pre-wrap;
	word-wrap: break-word;
	word-break: normal;
}

body > * {
	padding: 0.5em 1em;
}

#attachments > * {
	border: 1px solid rgba(125,128,128,0.5);
	padding: 0.25em;
	margin-right: 1em;
}
	</style>
</head>
<body></body>
</html>`,

	msgHtml = msg => cleanHtml(msg.html(), msg.attachments(), '#rl-msg-' + msg.hash),

	toggleTag = (message, keyword) => {
		const lower = keyword.toLowerCase(),
			flags = message.flags,
			isSet = flags.includes(lower);
		Remote.request('MessageSetKeyword', iError => {
			if (!iError) {
				isSet ? flags.remove(lower) : flags.push(lower);
			}
		}, {
			folder: message.folder,
			uids: message.uid,
			keyword: keyword,
			setAction: isSet ? 0 : 1
		})
	},

	/**
	 * @param {EmailCollectionModel} emails
	 * @param {Object} unic
	 * @param {Map} localEmails
	 */
	replyHelper = (emails, unic, localEmails) =>
		emails.forEach(email => {
			const key = email.email.toLowerCase();
			unic[key] || localEmails.has(key) || localEmails.set(key, email);
		});

export class MessageModel extends AbstractModel {
	constructor() {
		super();

		Object.assign(this, {
			folder: '',
			uid: 0,
			hash: '',
			from: new EmailCollectionModel,
			to: new EmailCollectionModel,
			cc: new EmailCollectionModel,
			bcc: new EmailCollectionModel,
			sender: new EmailCollectionModel,
			replyTo: new EmailCollectionModel,
			deliveredTo: new EmailCollectionModel,
			body: null,
			draftInfo: [],
			dkim: [],
			spf: [],
			dmarc: [],
			messageId: '',
			inReplyTo: '',
			references: '',
//			autocrypt: ko.observableArray(),
			hasVirus: null, // or boolean when scanned
			priority: 3, // Normal
			senderEmailsString: '',
			senderClearEmailsString: '',
			isSpam: false,
			spamScore: 0,
			spamResult: '',
			size: 0,
			readReceipt: '',
			preview: null,

			attachments: ko.observableArray(new AttachmentCollectionModel),
			threads: ko.observableArray(),
			threadUnseen: ko.observableArray(),
			unsubsribeLinks: ko.observableArray(),
			flags: ko.observableArray(),
			headers: ko.observableArray(new MimeHeaderCollectionModel)
		});

		addObservablesTo(this, {
			subject: '',
			plain: '',
			html: '',
			dateTimestamp: 0,
			dateTimestampSource: 0,

			// Also used by Selector
			focused: false,
			selected: false,
			checked: false,

			isHtml: false,
			hasImages: false,
			hasExternals: false,
			hasTracking: false,

			encrypted: false,

			pgpSigned: null,
			pgpEncrypted: null,
			pgpDecrypted: false,

			smimeSigned: null,
			smimeEncrypted: null,
			smimeDecrypted: false,

			// rfc8621
			id: '',
//			threadId: ''

			/**
			 * Basic support for Linked Data (Structured Email)
			 * https://json-ld.org/
			 * https://structured.email/
			 **/
			linkedData: []
		});

		addComputablesTo(this, {
			attachmentIconClass: () =>
				this.encrypted() ? 'lock-keyhole' : FileInfo.getAttachmentsIconClass(this.attachments()),
			threadsLen: () => rl.app.messageList.threadUid() ? 0 : this.threads().length,
			threadUnseenLen: () => rl.app.messageList.threadUid() ? 0 : this.threadUnseen().length,

			threadsLenText: () => {
				const unseenLen = this.threadUnseenLen();
				return this.threadsLen() + (unseenLen > 0 ? '/' + unseenLen : '');
			},

			isUnseen: () => !this.flags().includes('\\seen'),
			isFlagged: () => this.flags().includes('\\flagged'),
			isDeleted: () => this.flags().includes('\\deleted'),
//			isJunk: () => this.flags().includes('$junk') && !this.flags().includes('$nonjunk'),
//			isPhishing: () => this.flags().includes('$phishing'),

			tagOptions: () => {
				const tagOptions = [];
				FolderUserStore.currentFolder().optionalTags().forEach(value => {
					let lower = value.toLowerCase();
					tagOptions.push({
						css: 'msgflag-' + lower,
						value: value,
						checked: this.flags().includes(lower),
						label: i18n('MESSAGE_TAGS/'+lower, 0, value),
						toggle: (/*obj*/) => toggleTag(this, value)
					});
				});
				return tagOptions
			},

			whitelistOptions: () => {
				let options = [];
				if ('match' === SettingsUserStore.viewImages()) {
					let from = this.from[0],
						list = SettingsUserStore.viewImagesWhitelist(),
						counts = {};
					this.html().match(/src=["']https?:\/\/[^"']+/gi)?.forEach(m => {
						try {
							m = '://' + new URL(m.slice(5).replace(/&amp;/g, '&')).host;
						} catch {
							return;
						}
						if (counts[m]) {
							++counts[m];
						} else {
							counts[m] = 1;
							options.push(m);
						}
					});
					options = options.filter(txt => !list.includes(txt)).sort((a,b) => (counts[a] < counts[b])
						? 1
						: (counts[a] > counts[b] ? -1 : a.localeCompare(b))
					);
					from && options.unshift(from.email);
				}
				return options;
			}
		});

		this.smimeSigned.subscribe(value =>
			value?.body && MimeToMessage(atob(value.body), this)
		);
	}

	/**
	 * A passed check of the receiving server that is about the domain of the visible sender.
	 * A check alone can belong to any domain, also to one of a forger.
	 * @param {string} type dkim, dmarc or spf
	 * @returns {Array|undefined} [status, checked domain, full text]
	 */
	senderAuth(type) {
		const domains = this.from.map(({ email }) => IDN.toASCII(email).split('@').pop().toLowerCase()),
			forSender = domain => domain && domains.length
				&& domains.every(sender => sender === domain || sender.endsWith('.' + domain)),
			dmarc = this.dmarc.filter(item => forSender(item[1])).map(item => item[0]),
			passed = this[type].filter(item => 'pass' === item[0]);
		return dmarc.includes('fail')
			? undefined
			: passed.find(item => forSender(item[1])) || (dmarc.includes('pass') ? passed[0] : undefined);
	}

	get requestHash() {
		return b64EncodeJSONSafe({
			folder: this.folder,
			uid: this.uid,
			mimeType: RFC822,
			fileName: (this.subject() || 'message') + '-' + this.hash + '.eml',
			accountHash: SettingsGet('accountHash')
		});
	}

	toggleTag(keyword) {
		toggleTag(this, keyword);
	}

	spamStatus() {
		let spam = this.spamResult;
		return spam ? i18n(this.isSpam ? 'GLOBAL/SPAM' : 'GLOBAL/NOT_SPAM') + ': ' + spam : '';
	}

	/**
	 * @returns {string}
	 */
	friendlySize() {
		return FileInfo.friendlySize(this.size);
	}

	computeSenderEmail() {
		const list = this[
			[FolderUserStore.sentFolder(), FolderUserStore.draftsFolder()].includes(this.folder) ? 'to' : 'from'
		];
		this.senderEmailsString = list.toString(true);
		this.senderClearEmailsString = list.map(email => email?.email).filter(email => email).join(', ');
	}

	/**
	 * @param {FetchJsonMessage} json
	 * @returns {boolean}
	 */
	revivePropertiesFromJson(json) {
		if (super.revivePropertiesFromJson(json)) {
//			this.foundCIDs = isArray(json.FoundCIDs) ? json.FoundCIDs : [];
//			this.attachments(AttachmentCollectionModel.reviveFromJson(json.attachments, this.foundCIDs));
//			this.headers(MimeHeaderCollectionModel.reviveFromJson(json.headers));

			this.computeSenderEmail();

			let value, headers = this.headers();
/*			// These could be by Envelope or MIME
			this.messageId = headers.valueByName('Message-Id');
			this.subject(headers.valueByName('Subject'));
			this.sender = EmailCollectionModel.fromString(headers.valueByName('Sender'));
			this.from = EmailCollectionModel.fromArray(headers.valueByName('From'));
			this.replyTo = EmailCollectionModel.fromArray(headers.valueByName('Reply-To'));
			this.to = EmailCollectionModel.fromArray(headers.valueByName('To'));
			this.cc = EmailCollectionModel.fromArray(headers.valueByName('Cc'));
			this.bcc = EmailCollectionModel.fromArray(headers.valueByName('Bcc'));
			this.inReplyTo = headers.valueByName('In-Reply-To');

			this.deliveredTo = EmailCollectionModel.fromString(headers.valueByName('Delivered-To'));
*/
			// Priority
			value = ['X-MSMail-Priority', 'Importance', 'X-Priority']
				.map(name => headers.valueByName(name)?.trim()[0] || '').join('');
			if (/[h12]/i.test(value)) {
				this.priority = 1;
			} else if (/[l45]/i.test(value)) {
				this.priority = 5;
			}

			// Unsubscribe links
			if (value = headers.valueByName('List-Unsubscribe')) {
				this.unsubsribeLinks([...value.matchAll(/<\s*([^<>\s]+)\s*>/g)]
					.map(([, link]) => link)
					.filter(link => /^(https?|mailto):/i.test(link)));
			}

			if (headers.valueByName('X-Virus')) {
				this.hasVirus = true;
			}
			if (value = headers.valueByName('X-Virus-Status')) {
				if (value.includes('infected')) {
					this.hasVirus = true;
				} else if (value.includes('clean')) {
					this.hasVirus = false;
				}
			}
/*
			if (value = headers.valueByName('X-Virus-Scanned')) {
				this.virusScanned(value);
			}

			// https://autocrypt.org/level1.html#the-autocrypt-header
			headers.valuesByName('Autocrypt').forEach(value => {
				this.autocrypt.push(new MimeHeaderAutocryptModel(value));
			});
*/
			return true;
		}
	}

	/**
	 * @return string
	 */
	lineAsCss(flags=1) {
		let classes = [];
		forEachObjectEntry({
			selected: this.selected(),
			checked: this.checked(),
			unseen: this.isUnseen(),
			focused: this.focused(),
			priorityHigh: this.priority === 1,
			withAttachments: !!this.attachments().length,
			// hasChildrenMessage: 1 < this.threadsLen()
		}, (key, value) => value && classes.push(key));
		flags && this.flags().forEach(value => classes.push('msgflag-'+value));
		return classes.join(' ');
	}

	/**
	 * What the row shows only as a color or an icon
	 */
	stateText() {
		return [
			this.isUnseen() && i18n('MESSAGE_LIST/MENU_SELECT_UNSEEN'),
			this.isFlagged() && i18n('MESSAGE_LIST/MENU_SELECT_FLAGGED'),
			this.attachments().length && i18n('GLOBAL/ATTACHMENTS')
		].filter(v => v).join(', ');
	}

	indent() {
		return this.level ? 'margin-left:'+this.level+'em' : null;
	}

	/**
	 * @returns {string}
	 */
	viewRaw() {
		return serverRequestRaw('ViewAsPlain', this.requestHash);
	}

	/**
	 * @returns {string}
	 */
	downloadLink() {
		return serverRequestRaw('Download', this.requestHash);
	}

	/**
	 * @param {Object} excludeEmails
	 * @returns {Array}
	 */
	replyEmails(excludeEmails) {
		const
			result = new Map(),
			unic = excludeEmails || {};
		replyHelper(this.replyTo, unic, result);
		result.size || replyHelper(this.from, unic, result);
		return result.size ? [...result.values()] : this.to[0] ? [this.to[0]] : [];
	}

	/**
	 * @param {Object} excludeEmails
	 * @param {Object} ownEmails All addresses of the user, an answer to all must not go to them
	 * @returns {Array.<Array>}
	 */
	replyAllEmails(excludeEmails, ownEmails) {
		const
			toResult = new Map(),
			ccResult = new Map(),
			unic = excludeEmails || {};

		replyHelper(this.replyTo, unic, toResult);
		toResult.size || replyHelper(this.from, unic, toResult);

		replyHelper(this.to, ownEmails || unic, toResult);

		replyHelper(this.cc, ownEmails || unic, ccResult);

		toResult.size || ccResult.size || replyHelper(this.to, {}, toResult);

		return [[...toResult.values()], [...ccResult.values()]];
	}

	viewBody(html) {
		const body = this.body;
		if (body) {
			if (html) {
				let result = msgHtml(this);
				this.hasExternals(result.hasExternals);
				this.hasImages(!!result.hasExternals);
				this.hasTracking(!!result.tracking);
				this.linkedData(result.linkedData);
				body.innerHTML = result.html;
				if (!this.isSpam && FolderUserStore.spamFolder() != this.folder) {
					if ('always' === SettingsUserStore.viewImages()) {
						this.showExternalImages();
					}
					if ('match' === SettingsUserStore.viewImages()) {
						this.showExternalImages(1);
					}
				}
			} else {
				body.innerHTML = plainToHtml(
					(this.plain()
						? this.plain()
							// Show where the signed text starts and ends, when there is more
							.replace(isSignedText(this.plain())
								? /-----BEGIN PGP (SIGNED MESSAGE-----(\r?\n[^\r\n]+)+|SIGNATURE-----[\s\S]*)/g
								: '', '')
							.trim()
						: htmlToPlain(body.innerHTML || msgHtml(this).html)
					)
				);
				this.hasImages(false);
			}
			body.classList.toggle('html', html);
			body.classList.toggle('plain', !html);
			this.isHtml(html);
			return true;
		}

	}

	viewHtml() {
		return this.html() && this.viewBody(true);
	}

	viewPlain() {
		return this.viewBody(false);
	}

	swapColors() {
		const cl = this.body?.classList;
		cl && cl.toggle('swapColors');
	}

	/**
	 * @param {boolean=} print = false
	 */
	popupMessage(print) {
		const
			timeStampInUTC = this.dateTimestamp() || 0,
			ccLine = this.cc.toString(),
			bccLine = this.bcc.toString(),
			m = 0 < timeStampInUTC ? new Date(timeStampInUTC * 1000) : null,
			win = open('', 'sm-msg-'+this.requestHash
				,SettingsUserStore.messageNewWindow() ? 'innerWidth=' + elementById('V-MailMessageView').clientWidth : ''
			),
			sdoc = win.document,
			subject = encodeHtml(this.subject()),
			mode = this.isHtml() ? 'div' : 'pre',
			to = `<div>${encodeHtml(i18n('GLOBAL/TO'))}: ${encodeHtml(this.to)}</div>`
				+ (ccLine ? `<div>${encodeHtml(i18n('GLOBAL/CC'))}: ${encodeHtml(ccLine)}</div>` : '')
				+ (bccLine ? `<div>${encodeHtml(i18n('GLOBAL/BCC'))}: ${encodeHtml(bccLine)}</div>` : ''),
			style = getComputedStyle(doc.querySelector('.messageView')),
			prop = property => style.getPropertyValue(property);
		let attachments = '';
		this.attachments.forEach(attachment => {
			const name = encodeHtml(attachment.fileName);
			// Browsers do not open a data: address, but save it
			attachments += `<a href="${encodeHtml(attachment.linkDownload())}"${
				attachment.url ? ` download="${name}"` : ''}>${name}</a>`;
		});
		// As functions, because "$&" and the like in a string have a meaning
		sdoc.write(PreviewHTML
			.replace('<title>', () => '<title>'+subject)
			// eslint-disable-next-line max-len
			.replace('<body>', () => `<body style="background-color:${prop('background-color')};color:${prop('color')}"><header><h1>${subject}</h1><time>${encodeHtml(m ? m.format('LLL',0,LanguageStore.hourCycle()) : '')}</time><div>${encodeHtml(this.from)}</div>${to}</header><${mode}>${this.bodyAsHTML()}</${mode}>`)
			.replace('</body>', () => `<div id="attachments">${attachments}</div></body>`)
		);
		sdoc.close();
		(true === print) && setTimeout(() => win.print(), 100);
	}

	printMessage() {
		this.popupMessage(true);
	}

	/**
	 * @returns {MessageModel}
	 *//*
	clone() {
		let self = new MessageModel();
		// Clone message values
		forEachObjectEntry(this, (key, value) => {
			if (ko.isObservable(value)) {
				ko.isComputed(value) || self[key](value());
			} else if (!isFunction(value)) {
				self[key] = value;
			}
		});
		self.computeSenderEmail();
		return self;
	}*/

	/**
	 * @param {boolean=} whitelist Only what the user allowed in the settings
	 */
	showExternalImages(whitelist) {
		const body = this.body;
		if (body && this.hasImages()) {
			let rules;
			if (whitelist) {
				rules = SettingsUserStore.viewImagesWhitelist().toLowerCase().split(/[\s,;]+/)
					.map(rule => rule.match(/^(.+?)((?:\+(?:spf|dkim|dmarc))*)$/))
					.filter(rule => rule && rule[2].split('+').every(type => !type || this.senderAuth(type)))
					.map(rule => rule[1]);
				if (rules.some(rule => isAllowedSender(rule, this.from[0]?.email.toLowerCase()))) {
					rules = null;
				}
			}
			let hasImages = false,
				isValid = src => {
					if (!rules || rules.some(rule => isAllowedImage(rule, src))) {
						return true;
					}
					hasImages = true;
				},
				attr = 'data-x-src',
				src, useProxy = !!SettingsGet('proxyExternalImages');
			body.querySelectorAll('img[' + attr + ']').forEach(node => {
				src = node.getAttribute(attr);
				if (isValid(src)) {
					node.src = useProxy ? proxy(src) : src;
				}
			});

			this.hasImages(hasImages);
		}
	}

	/**
	 * @returns {string}
	 */
	bodyAsHTML() {
		if (this.body) {
			let clone = this.body.cloneNode(true);
			clone.querySelectorAll('.sm-bq-switcher').forEach(
				node => node.replaceWith(node.lastElementChild)
			);
			return (clone.querySelector('.mail-body') || clone).innerHTML;
		}
		let result = msgHtml(this);
		return result.html || plainToHtml(this.plain());
	}

}
