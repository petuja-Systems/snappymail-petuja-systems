import ko from 'ko';
import { addObservablesTo, addComputablesTo, addSubscribablesTo } from 'External/ko';

import { UNUSED_OPTION_VALUE } from 'Common/Consts';
import { ScopeFolderList, ScopeMessageList, ScopeMessageView } from 'Common/Enums';

import {
	ComposeType,
	ClientSideKeyNameMessageHeaderFullInfo,
	ClientSideKeyNameMessageAttachmentControls,
	FolderType,
	MessageSetAction
} from 'Common/EnumsUser';
import { RFC822 } from 'Common/File';
import {
	doc,
	elementById,
	keyScopeReal,
	Settings,
	SettingsCapa,
	fireEvent,
	stopEvent,
	addShortcut,
	registerShortcut,
	formFieldFocused
} from 'Common/Globals';

import { arrayLength } from 'Common/Utils';
import { download, downloadZip, mailToHelper, showMessageComposer, moveAction } from 'Common/UtilsUser';
import { isFullscreen, exitFullscreen, toggleFullscreen } from 'Common/Fullscreen';
import { staticLink } from 'Common/Links';

import { SMAudio } from 'Common/Audio';
import { encodeHtml } from 'Common/HtmlEncoding';
import { htmlToPlain } from 'Common/Html';

import { i18n, i18nHtml, getErrorMessage } from 'Common/Translator';

import { AppUserStore } from 'Stores/User/App';
import { SettingsUserStore } from 'Stores/User/Settings';
import { AccountUserStore } from 'Stores/User/Account';
import { FolderUserStore, isAllowedKeyword } from 'Stores/User/Folder';
import { MessageUserStore } from 'Stores/User/Message';
import { MessagelistUserStore } from 'Stores/User/Messagelist';

import * as Local from 'Storage/Client';

import Remote from 'Remote/User/Fetch';

import { decorateKoCommands } from 'Knoin/Knoin';
import { AbstractViewRight } from 'Knoin/AbstractViews';

import { PgpUserStore } from 'Stores/User/Pgp';

import { MimeToMessage, isSignedText } from 'Mime/Utils';
import { bytesToString } from 'Mime/Encoding';

import { MessageModel } from 'Model/Message';

import { showScreenPopup } from 'Knoin/Knoin';
import { OpenPgpImportPopupView } from 'View/Popup/OpenPgpImport';
import { GnuPGUserStore } from 'Stores/User/GnuPG';
import { OpenPGPUserStore } from 'Stores/User/OpenPGP';
import { IdentityUserStore } from 'Stores/User/Identity';

import { Passphrases } from 'Storage/Passphrases';

const
	oMessageScrollerDom = () => elementById('messageItem') || {},

	currentMessage = MessageUserStore.message,

	setAction = action => {
		const message = currentMessage();
		message && MessagelistUserStore.setAction(message.folder, action, [message]);
	},

	fetchRaw = url => rl.fetch(url).then(response => response.ok && response.text()),
	fetchBytes = url => rl.fetch(url).then(response => response.ok && response.arrayBuffer())
		.then(buffer => buffer && bytesToString(new Uint8Array(buffer))),

	// Say in the user's language who signed and what is wrong with it, followed by the technical reason
	signatureState = (result, partial) => {
		const { success, signer, error, otherSender } = result;
		return {
			success,
			error: success ? '' : [i18n('CRYPTO/SIGNATURE_NOT_VERIFIED'), error].filter(text => text).join(': '),
			signer: success && signer ? i18n('CRYPTO/GOOD_SIGNATURE', { USER: signer }) : '',
			warning: success ? [
				otherSender && i18n('CRYPTO/SIGNATURE_OTHER_SENDER'),
				partial && i18n('CRYPTO/SIGNATURE_PARTIAL')
			].filter(text => text).join(' ') : ''
		};
	},

	// The decrypted content is only a part of the message, then a signature in it does not cover the rest
	setPartlySigned = message => [message.pgpSigned, message.smimeSigned].forEach(signed =>
		signed() && signed({ ...signed(), partial: true })
	),

	// Does the message have more than the signed content?
	isPartlySigned = (message, { partial, sigPartId, bodyPart }) => partial
		|| (!sigPartId && !bodyPart && !!(message.html() || message.attachments.length || !isSignedText(message.plain())));

export class MailMessageView extends AbstractViewRight {
	constructor() {
		super();

		const
			/**
			 * @param {Function} fExecute
			 * @param {Function} fCanExecute = true
			 * @returns {Function}
			 */
			createCommand = (fExecute, fCanExecute) => {
				let fResult = () => {
						fCanExecute() && fExecute.call(null);
						return false;
					};
				fResult.canExecute = fCanExecute;
				return fResult;
			},

			createCommandReplyHelper = type =>
				createCommand(() => this.replyOrforward(type), this.canBeRepliedOrForwarded),

			createCommandActionHelper = (folderType, bDelete) =>
				createCommand(() => {
					const message = currentMessage();
					if (message) {
						currentMessage(null);
						rl.app.moveMessagesToFolderType(folderType, message.folder, new Set([message.uid]), bDelete);
					}
				}, this.messageVisible),
			createCommandSetHelper = action =>
				createCommand(() => setAction(action), this.messageVisible),
			createCommandDeleteHelper = () =>
				createCommand(() => {
					/**
					 * When FolderUserStore.trashFolder is set to "Do not use",
					 * flag as \Deleted for removal by later EXPUNGE
					 */
					if (UNUSED_OPTION_VALUE === FolderUserStore.trashFolder()) {
						setAction(MessageSetAction.SetDeleted);
					} else {
						const message = currentMessage();
						if (message) {
							currentMessage(null);
							rl.app.moveMessagesToFolderType(FolderType.Trash, message.folder, new Set([message.uid]));
						}
					}
				}, this.messageVisible);

		this.msgDefaultAction = SettingsUserStore.msgDefaultAction;
		this.simpleAttachmentsList = SettingsUserStore.simpleAttachmentsList;
		this.messageViewLogoUrl = staticLink('images/petuja-systems-logo.svg');

		addObservablesTo(this, {
			showAttachmentControls: !!Local.get(ClientSideKeyNameMessageAttachmentControls),
			downloadAsZipLoading: false,
			showFullInfo: '1' === Local.get(ClientSideKeyNameMessageHeaderFullInfo),
			// bootstrap dropdown
			actionsMenu: null,
			// viewer
			viewFromShort: '',
			nowTracking: false
		});

		this.moveAction = moveAction;

		const attachmentsActions = Settings.app('attachmentsActions');
		this.attachmentsActions = ko.observableArray(arrayLength(attachmentsActions) ? attachmentsActions : []);

		this.hasCheckedMessages = MessagelistUserStore.hasChecked;
		this.archiveAllowed = MessagelistUserStore.archiveAllowed;
		this.canMarkAsSpam = MessagelistUserStore.canMarkAsSpam;
		this.isDraftFolder = MessagelistUserStore.isDraftFolder;
		this.isSpamFolder = MessagelistUserStore.isSpamFolder;

		this.message = currentMessage;
		this.messageLoadingThrottle = MessageUserStore.loading;
		MessageUserStore.loading.subscribe(loading => loading || this.showCheckedSignatures());
		this.messageError = MessageUserStore.error;

		this.fullScreenMode = isFullscreen;
		this.toggleFullScreen = toggleFullscreen;

		this.downloadAsZipError = ko.observable(false).extend({ falseTimeout: 7000 });

		this.messageDomFocused = ko.observable(false).extend({ rateLimit: 0 });

		// viewer
		this.viewHash = '';

		addComputablesTo(this, {
			allowAttachmentControls: () => arrayLength(attachmentsActions) && SettingsCapa('AttachmentsActions'),

			downloadAsZipAllowed: () => this.attachmentsActions.includes('zip')
				&& (currentMessage()?.attachments || [])
					.filter(item => item?.checked() && item?.download /*&& !item?.isLinked()*/)
					.length,

			tagsAllowed: () => FolderUserStore.currentFolder()?.tagsAllowed(),

			messageVisible: () => !MessageUserStore.loading() && !!currentMessage(),

			tagsToHTML: () => currentMessage()?.flags().map(value => {
				if (!isAllowedKeyword(value)) {
					return '';
				}
				const encodedValue = encodeHtml(value);
				return '<span class="focused msgflag-'+encodedValue+'">'
					+ i18n('MESSAGE_TAGS/'+value, 0, encodedValue)
					+ '</span>';
			}).join(' '),

			askReadReceipt: () => currentMessage()?.readReceipt
				&& !(MessagelistUserStore.isDraftFolder() || MessagelistUserStore.isSentFolder())
				&& !currentMessage()?.flags().includes('$mdnsent')
				&& !currentMessage()?.flags().includes('\\answered'),

			// Everybody can be named as the receiver of the receipt
			readReceiptIcon: () => {
				const message = currentMessage(), address = message?.readReceipt || '';
				return message?.from.some(({ email }) =>
					email?.toLowerCase() === address.replace(/^[^<>]*<([^<>]+)>\s*$/, '$1').trim().toLowerCase()
				) ? 'mail' : 'triangle-alert';
			},

			listAttachments: () => currentMessage()?.attachments()
				.filter(item => SettingsUserStore.listInlineAttachments() || !item.isLinked()),
//			hasAttachments: () => currentMessage()?.attachments()?.length,
			hasAttachments: () => currentMessage()?.attachments()
				.some(item => SettingsUserStore.listInlineAttachments() || !item.isLinked()),
//			listInline: () => currentMessage()?.attachments().filter(item => item.isLinked()),
//			hasInline: () => currentMessage()?.attachments().some(item => item.isLinked()),

			canBeRepliedOrForwarded: () => !MessagelistUserStore.isDraftFolder() && this.messageVisible(),

			dkimData: () => {
				const message = currentMessage();
				// The result can arrive after the message was selected
				MessageUserStore.loading();
				return message?.senderAuth('dkim')
					|| message?.dkim.find(([status]) => !['none', 'pass'].includes(status))
					|| ['none', '', ''];
			},

			dkimIcon: () => {
				switch (this.dkimData()[0]) {
					case 'none':
						return '';
					case 'pass':
						return 'check';
					default:
						return 'x';
				}
			},
			dkimIconClass: () => 'pass' === this.dkimData()[0] ? 'ui-icon-color-green' : 'ui-icon-color-red',

			dkimTitle:() => {
				const dkim = this.dkimData();
				return dkim[0] ? dkim[2] || 'DKIM: ' + dkim[0] : '';
			},

			showWhitelistOptions: () => 'match' === SettingsUserStore.viewImages(),

			firstUnsubsribeLink: () => currentMessage()?.unsubsribeLinks()[0] || '',

			pgpSupported: () => currentMessage() && PgpUserStore.isSupported(),

			canBeUndeleted: () => currentMessage()?.isDeleted(),

			messageListOrViewLoading:
				() => MessagelistUserStore.isLoading() | MessageUserStore.loading()
		});

		addSubscribablesTo(this, {
			message: message => {
				if (message) {
					if (this.viewHash !== message.hash) {
						this.scrollMessageToTop();
					}
					this.viewHash = message.hash;
					// TODO: make first param a user setting #683
					this.viewFromShort(message.from.toHTML(true));
					this.nowTracking(false);
				} else {
					MessagelistUserStore.selectedMessage(null);

					this.viewHash = '';

					this.scrollMessageToTop();
				}
			},

			showFullInfo: value => Local.set(ClientSideKeyNameMessageHeaderFullInfo, value ? '1' : '0')
		});

		// commands
		this.replyCommand = createCommandReplyHelper(ComposeType.Reply);
		this.replyAllCommand = createCommandReplyHelper(ComposeType.ReplyAll);
		this.forwardCommand = createCommandReplyHelper(ComposeType.Forward);
		this.forwardAsAttachmentCommand = createCommandReplyHelper(ComposeType.ForwardAsAttachment);
		this.editAsNewCommand = createCommandReplyHelper(ComposeType.EditAsNew);

//		this.deleteCommand = createCommandActionHelper(FolderType.Trash);
		// User setting hideDeleted || immediatelyMoveToTrash ??
		this.deleteCommand = createCommandDeleteHelper();
		// User setting !hideDeleted && !immediatelyMoveToTrash ??
		this.undeleteCommand = createCommandSetHelper(MessageSetAction.UnsetDeleted);
		this.deleteWithoutMoveCommand = createCommandActionHelper(FolderType.Trash, true);
		this.archiveCommand = createCommandActionHelper(FolderType.Archive);
		this.spamCommand = createCommandActionHelper(FolderType.Junk);
		this.notSpamCommand = createCommandActionHelper(FolderType.Inbox);

		decorateKoCommands(this, {
			editCommand: self => self.messageVisible(),
			moveCommand: self => self.messageVisible(),
			copyCommand: self => self.messageVisible(),
			goUpCommand: self => !self.messageListOrViewLoading(),
			goDownCommand: self => !self.messageListOrViewLoading()
		});
	}

	toggleFullInfo() {
		this.showFullInfo(!this.showFullInfo());
	}

	/**
	 * The server can check a signature while it loads the message (auto_verify_signatures),
	 * but it does not compare the signer with the sender.
	 */
	showCheckedSignatures() {
		const message = currentMessage(), pgp = message?.pgpSigned(), smime = message?.smimeSigned();
		if (pgp?.success && null == pgp.warning) {
			const result = GnuPGUserStore.signatureResult({ ...pgp, status: 0 }, message.from[0]?.email);
			message.pgpSigned({ ...pgp, ...signatureState(result, isPartlySigned(message, pgp)) });
		}
		if (smime?.success && null == smime.warning) {
			message.smimeSigned({ ...smime, body: null, ...signatureState({ success: true }, smime.partial) });
		}
	}

	closeMessage() {
		currentMessage(null);
	}

	editCommand() {
		this.replyOrforward(ComposeType.Draft);
	}

	moveOrCopy(vm, event, mode) {
		if (vm && event?.preventDefault) {
			stopEvent(event);
		}
		this.actionsMenu().ddBtn.hide();
		AppUserStore.focusedState(ScopeFolderList);
		moveAction(mode);
		const folderList = elementById('V-MailFolderList');
		(folderList?.querySelector('li a.focused') || folderList?.querySelector('li a.selectable'))?.focus();
	}

	moveCommand(vm, event) {
		this.moveOrCopy(vm, event, 1);
	}

	copyCommand(vm, event) {
		this.moveOrCopy(vm, event, 2);
	}

	setUnseen() {
		setAction(MessageSetAction.UnsetSeen);
		currentMessage(null);
	}

	goUpCommand() {
		fireEvent('mailbox.message-list.selector.go-up',
			!!currentMessage() // bForceSelect
		);
	}

	goDownCommand() {
		fireEvent('mailbox.message-list.selector.go-down',
			!!currentMessage() // bForceSelect
		);
	}

	/**
	 * @param {string} sType
	 * @returns {void}
	 */
	async replyOrforward(sType) {
		const message = currentMessage();
		message
		&& (![ComposeType.Draft, ComposeType.EditAsNew].includes(sType) || await this.decryptToEdit())
		&& showMessageComposer([sType, message]);
	}

	/**
	 * Without this the editor gets the encrypted data instead of the text
	 */
	async decryptToEdit() {
		const message = currentMessage();
		return (message.pgpEncrypted() && !message.pgpDecrypted())
			? this.pgpDecrypt()
			: (!message.smimeEncrypted() || message.smimeDecrypted() || this.smimeDecrypt());
	}

	onBuild(dom) {
		const eqs = (ev, s) => ev.target.closestWithin(s, dom),
			focusMessageList = () => {
				AppUserStore.focusedState(ScopeMessageList);
				elementById('V-MailMessageList')?.querySelector('.b-content')?.focus();
			};

		dom.addEventListener('focusin', () => AppUserStore.focusedState(ScopeMessageView));
		dom.addEventListener('click', event => {
			let el = eqs(event, 'a');
			if (el && 0 === event.button && mailToHelper(el.href)) {
				stopEvent(event);
				return;
			}

			el = eqs(event, '.attachmentsPlace .showPreview');
			if (el) {
				const attachment = ko.dataFor(el), url = attachment?.linkDownload();
//				if (url && FileType.Eml === attachment.fileType) {
				if (url && RFC822 == attachment.mimeType) {
					stopEvent(event);
					fetchBytes(url).then(data => {
						const oMessage = new MessageModel();
						MimeToMessage(data, oMessage, true);
						// cleanHTML
						oMessage.popupMessage();
					});
				}
				return;
			}

			el = eqs(event, '.attachmentsPlace .showPreplay');
			if (el) {
				stopEvent(event);
				const attachment = ko.dataFor(el);
				if (attachment && SMAudio.supported) {
					switch (true) {
						case SMAudio.supportedMp3 && attachment.isMp3():
							SMAudio.playMp3(attachment.linkDownload(), attachment.fileName);
							break;
						case SMAudio.supportedOgg && attachment.isOgg():
							SMAudio.playOgg(attachment.linkDownload(), attachment.fileName);
							break;
						case SMAudio.supportedWav && attachment.isWav():
							SMAudio.playWav(attachment.linkDownload(), attachment.fileName);
							break;
						// no default
					}
				}
				return;
			}

			el = eqs(event, '.attachmentItem');
			if (el) {
				const attachment = ko.dataFor(el), url = attachment?.linkDownload();
				if (url) {
					if ('application/pgp-keys' == attachment.mimeType
					 && (OpenPGPUserStore.isSupported() || GnuPGUserStore.isSupported())) {
						fetchRaw(url).then(text =>
							showScreenPopup(OpenPgpImportPopupView, [text])
						);
					} else {
						download(url, attachment.fileName);
					}
				}
			}

			if (eqs(event, '.messageItemHeader .subjectParent .flagParent')) {
				setAction(currentMessage()?.isFlagged() ? MessageSetAction.UnsetFlag : MessageSetAction.SetFlag);
			}
		});

		keyScopeReal.subscribe(value => this.messageDomFocused(
			ScopeMessageView === value && !dom.contains(doc.activeElement)
		));

		// initShortcuts

		// exit fullscreen, back
		addShortcut('escape', '', ScopeMessageView, () => {
			if (!this.viewModelDom.hidden && currentMessage()) {
				const preview = SettingsUserStore.usePreviewPane();
				if (isFullscreen()) {
					exitFullscreen();
					if (preview) {
						focusMessageList();
					}
				} else if (!preview) {
					currentMessage(null);
				} else {
					focusMessageList();
				}

				return false;
			}
		});

		// fullscreen
		addShortcut('enter,open', '', ScopeMessageView, () => {
			if (!formFieldFocused()) {
				isFullscreen() || toggleFullscreen();
				return false;
			}
		});

		// reply
		registerShortcut('r,mailreply', '', [ScopeMessageList, ScopeMessageView], () => {
			if (currentMessage()) {
				this.replyCommand();
				return false;
			}
			return true;
		});

		// replyAll
		registerShortcut('a', '', [ScopeMessageList, ScopeMessageView], () => {
			if (currentMessage()) {
				this.replyAllCommand();
				return false;
			}
		});
		registerShortcut('mailreply', 'shift', [ScopeMessageList, ScopeMessageView], () => {
			if (currentMessage()) {
				this.replyAllCommand();
				return false;
			}
		});

		// forward
		registerShortcut('f,mailforward', '', [ScopeMessageList, ScopeMessageView], () => {
			if (currentMessage()) {
				this.forwardCommand();
				return false;
			}
		});

		// message information
		registerShortcut('i', 'meta', [ScopeMessageList, ScopeMessageView], () => {
			currentMessage() && this.toggleFullInfo();
			return false;
		});

		// toggle message blockquotes
		registerShortcut('b', '', [ScopeMessageList, ScopeMessageView], () => {
			const message = currentMessage();
			if (message?.body) {
				message.body.querySelectorAll('details').forEach(node => node.open = !node.open);
				return false;
			}
		});

		addShortcut('b', 'shift', [ScopeMessageList, ScopeMessageView], () => {
			if (!formFieldFocused()) {
				currentMessage()?.swapColors?.();
				return false;
			}
		});

		registerShortcut('arrowup,arrowleft', 'meta', [ScopeMessageList, ScopeMessageView], () => {
			this.goUpCommand();
			return false;
		});

		registerShortcut('arrowdown,arrowright', 'meta', [ScopeMessageList, ScopeMessageView], () => {
			this.goDownCommand();
			return false;
		});

		// delete
		addShortcut('delete', '', ScopeMessageView, () => {
			if (!formFieldFocused()) {
				this.deleteCommand();
				return false;
			}
		});
		addShortcut('delete', 'shift', ScopeMessageView, () => {
			if (!formFieldFocused()) {
				this.deleteWithoutMoveCommand();
				return false;
			}
		});

		// change focused state
		addShortcut('arrowleft', '', ScopeMessageView, () => {
			if (!formFieldFocused() && !isFullscreen() && currentMessage() && SettingsUserStore.usePreviewPane()
			 && !oMessageScrollerDom().scrollLeft) {
				focusMessageList();
				return false;
			}
		});

		MessageUserStore.bodiesDom(dom.querySelector('.bodyText'));
	}

	scrollMessageToTop() {
		oMessageScrollerDom().scrollTop = 0;
	}

	scrollMessageToLeft() {
		oMessageScrollerDom().scrollLeft = 0;
	}

	toggleAttachmentControls() {
		const b = !this.showAttachmentControls();
		this.showAttachmentControls(b);
		Local.set(ClientSideKeyNameMessageAttachmentControls, b);
	}

	downloadAsZip() {
		const hashes = (currentMessage()?.attachments || [])
			.map(item => item?.checked() /*&& !item?.isLinked()*/ ? item.download : '')
			.filter(v => v);
		downloadZip(
			currentMessage().subject(),
			hashes,
			() => this.downloadAsZipError(true),
			this.downloadAsZipLoading
		);
	}

	/**
	 * @param {MessageModel} oMessage
	 * @returns {void}
	 */
	showImages() {
		currentMessage().showExternalImages();
	}

	showTracking() {
		const msg = currentMessage(), body = msg?.body;
		if (body && msg.hasTracking()) {
			let attr = 'data-x-href-tracking';
			body.querySelectorAll('a['+attr+']').forEach(node => node.href = node.getAttribute(attr));
//			attr = 'data-x-src-tracking';
//			body.querySelectorAll('img['+attr+']').forEach(node => node.src = node.getAttribute(attr));
			this.nowTracking(true);
		}
	}

	whitelistText(txt) {
		let value = (SettingsUserStore.viewImagesWhitelist().trim() + '\n' + txt).trim();
/*
		if (currentMessage().senderAuth('spf')) value += '+spf';
		if (currentMessage().senderAuth('dkim')) value += '+dkim';
		if (currentMessage().senderAuth('dmarc')) value += '+dmarc';
*/
		SettingsUserStore.viewImagesWhitelist(value);
		Remote.saveSetting('ViewImagesWhitelist', value,
			(iError, data) => iError && alert(getErrorMessage(iError, data)));
		currentMessage().showExternalImages(1);
	}

	/**
	 * @returns {string}
	 */
	printableCheckedMessageCount() {
		const cnt = MessagelistUserStore.listCheckedOrSelectedUidsWithSubMails().size;
		return 0 < cnt ? (100 > cnt ? cnt : '99+') : '';
	}

	/**
	 * @param {MessageModel} oMessage
	 * @returns {void}
	 */
	readReceipt() {
		let oMessage = currentMessage();
		if (oMessage.readReceipt) {
			// The main address stays unknown to somebody who wrote to another one
			const identity = IdentityUserStore.findByEmails(
				[...oMessage.to, ...oMessage.cc, ...oMessage.bcc, ...oMessage.deliveredTo]
			);
			oMessage.flags.push('$mdnsent');
			Remote.request('SendReadReceiptMessage',
				iError => iError && oMessage.flags.remove('$mdnsent'),
				{
					messageFolder: oMessage.folder,
					messageUid: oMessage.uid,
					messageId: oMessage.messageId,
					identityID: identity?.id() || '',
					readReceipt: oMessage.readReceipt,
					subject: i18n('READ_RECEIPT/SUBJECT', { SUBJECT: oMessage.subject() }),
					plain: i18n('READ_RECEIPT/BODY', { 'READ-RECEIPT': identity?.email() || AccountUserStore.email() })
				}
			);
		}
	}

	newTag() {
		let message = currentMessage();
		if (message) {
			let keyword = prompt(i18n('MESSAGE/NEW_TAG'), '')?.replace(/[\s\\]+/g, '');
			if (keyword.length && isAllowedKeyword(keyword)) {
				message.toggleTag(keyword);
				FolderUserStore.currentFolder().permanentFlags.push(keyword);
			}
		}
	}

	pgpDecrypt() {
		const oMessage = currentMessage(),
			data = oMessage.pgpEncrypted(),
			around = oMessage.plain().split(/-----BEGIN PGP MESSAGE-----[\s\S]*?-----END PGP MESSAGE-----/),
			inline = 1 < around.length,
			before = around.shift().trim(),
			after = around.join('').trim(),
			partial = data.partial || before || after || (inline && oMessage.attachments.length);
		delete data.error;
		return PgpUserStore.decrypt(oMessage).then(result => {
			if (!result) {
				throw Error('No result');
			}
			if (result.data) {
				MimeToMessage(result.data, oMessage);
				partial && setPartlySigned(oMessage);
				if (before || after) {
					// Keep the readable text apart from the encrypted one
					const line = '-----',
						title = `${line} ${i18n('OPENPGP/ENCRYPTED_MESSAGE')} ${line}`,
						text = oMessage.plain() || htmlToPlain(oMessage.html());
					oMessage.plain([before, title, text, line, after].join('\n\n').trim());
					oMessage.html('');
				}
				oMessage.html() ? oMessage.viewHtml() : oMessage.viewPlain();
				// Checked together with the decryption, the signature is not available any more
				result.signed && oMessage.pgpSigned({
					...signatureState(result.signed, partial),
					decrypted: true
				});
			}
			oMessage.pgpDecrypted(true);
			return true;
		})
		.catch(e => {
			// The libraries describe their errors in English
			console.warn(e);
			data.error = i18n('OPENPGP/DECRYPT_FAILED');
		})
		.finally(() => {
			oMessage.pgpEncrypted(data);
		});
	}

	pgpVerify(/*self, event*/) {
		const oMessage = currentMessage()/*, ctrl = event.target.closest('.openpgp-control')*/,
			data = oMessage.pgpSigned();
		PgpUserStore.verify(oMessage).then(result => {
			if (result) {
				// Keep the part ids, to be able to verify again
				oMessage.pgpSigned({ ...data, ...signatureState(result, isPartlySigned(oMessage, data)) });
			} else {
				alert(i18n('CRYPTO/VERIFY_NO_KEY'));
			}
/*
			if (result?.success) {
				i18n('CRYPTO/GOOD_SIGNATURE', {
					USER: validKey.user + ' (' + validKey.id + ')'
				});
				message.getText()
			} else {
				const keyIds = arrayLength(signingKeyIds) ? signingKeyIds : null,
					additional = keyIds
						? keyIds.map(item => item?.toHex?.()).filter(v => v).join(', ')
						: '';

				i18n('CRYPTO/ERROR', {
					TYPE: 'OpenPGP',
					ERROR: 'message'
				}) + (additional ? ' (' + additional + ')' : '');
			}
*/
		}).catch(e => oMessage.pgpSigned({ ...data, ...signatureState({ success: false, error: e.message }) }));
	}

	async smimeDecrypt() {
		const message = currentMessage();
		const addresses = message.from.concat(message.to, message.cc, message.bcc).map(item => item.email),
			withKey = IdentityUserStore.filter(item => item.smimeKey() && item.smimeCertificate()),
			// Bcc, an alias or a mailing list has no address of the user in the message, then try each key
			matching = withKey.filter(item => addresses.includes(item.email())),
			data = message.smimeEncrypted(); // { partId: "1" }
		if (data) {
			delete data.error;
			let decrypted;
			for (const identity of (matching.length ? matching : withKey)) try {
				let pass, params = { ...data }; // clone
				params.folder = message.folder;
				params.uid = message.uid;
//				params.bodyPart = params.bodyPart?.raw;
				params.certificate = identity.smimeCertificate();
				params.privateKey = identity.smimeKey();
				if (identity.smimeKeyEncrypted()) {
					pass = await Passphrases.ask(identity,
						i18nHtml('SMIME/PRIVATE_KEY_OF', {EMAIL: identity.email()}),
						'CRYPTO/DECRYPT'
					);
					if (!pass) {
						return;
					}
					params.passphrase = pass?.password;
				}
				const { data: content, signed } = (await Remote.post('SMimeDecryptMessage', null, params))?.Result || {};
				if (content) {
					pass && pass.remember && Passphrases.handle(identity, pass.password);
					MimeToMessage(atob(content), message);
					data.partial && setPartlySigned(message);
					message.html() ? message.viewHtml() : message.viewPlain();
					signed && message.smimeSigned({ ...signatureState(signed, data.partial), decrypted: true });
					message.smimeDecrypted(true);
					decrypted = true;
					break;
				}
			} catch (e) {
				data.error = e.message;
			}
			if (decrypted) {
				delete data.error;
			} else {
				data.error = data.error || i18n('CRYPTO/NO_PRIVATE_KEY');
			}
			message.smimeEncrypted(data);
			return decrypted;
		}
	}

	smimeVerify(/*self, event*/) {
		const message = currentMessage(),
			currentData = message.smimeSigned(); // { partId: "1", micAlg: "pgp-sha256" }
		if (currentData) {
			const data = { ...currentData };
			delete data.error;
			delete data.success;
			message.smimeSigned(data);
			const params = { ...data }; // clone
			params.folder = message.folder;
			params.uid = message.uid;
			params.bodyPart = data.bodyPart?.rawText;
			params.sigPart = data.sigPart?.bodyRaw;
			Remote.post('SMimeVerifyMessage', null, params).then(response => {
				if (true === response?.Result?.success) {
					if (response.Result.body) {
						MimeToMessage(atob(response.Result.body), message);
						data.partial && setPartlySigned(message);
						message.html() ? message.viewHtml() : message.viewPlain();
					}
					message.smimeSigned({ ...data, ...signatureState({ success: true }, data.partial) });
				}
			}).catch(e => {
				// A failed request is not proof of a valid signature.
				message.smimeSigned({ ...data, ...signatureState({ success: false, error: e.message }) });
			});
		}
	}

}
