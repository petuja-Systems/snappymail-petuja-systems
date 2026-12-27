
import { ParseMime } from 'Mime/Parser';
import { decodeEncodedWords, decodeText } from 'Mime/Encoding';
import { AttachmentModel } from 'Model/Attachment';
import { FileInfo } from 'Common/File';
import { BEGIN_PGP_MESSAGE } from 'Stores/User/Pgp';

import { EmailModel } from 'Model/Email';

const BEGIN_PGP_SIGNED = '-----BEGIN PGP SIGNED MESSAGE-----',
	END_PGP_SIGNATURE = '-----END PGP SIGNATURE-----';

/**
 * Is it one inline signed text (RFC 9580 section 7) without anything before or after it
 */
export const isSignedText = text => {
	text = text.trim();
	return 0 === text.lastIndexOf(BEGIN_PGP_SIGNED)
		&& text.length - END_PGP_SIGNATURE.length === text.indexOf(END_PGP_SIGNATURE);
};

/**
 * @param string data Byte string: one character for each byte
 * @param MessageModel message
 * @param boolean isMail The data is a complete mail, and not something decrypted that can also be just a text
 */
export function MimeToMessage(data, message, isMail)
{
	const struct = ParseMime(data);
	if (struct.header('content-type') || (isMail && struct.headers)) {
		let html = struct.getByContentType('text/html'),
			subject = struct.headerValue('subject');
		html = html ? html.body : '';

		// Content-Type: ...; protected-headers="v1"
		subject && message.subject(subject);

		if (isMail) {
			const date = Date.parse(struct.headerValue('date'));
			date && message.dateTimestamp(date / 1000);
		}

		// EmailCollectionModel
		(isMail ? ['from','to','cc','bcc'] : ['from','to']).forEach(name => {
			const items = message[name];
			struct.headerValue(name)?.forEach(item => {
				item = new EmailModel(item.email, item.name);
				// Make them unique
				if (item.email && item.name || !items.find(address => address.email == item.email)) {
					items.push(item);
				}
			});
		});

		struct.forEach(part => {
			let cd = part.header('content-disposition'),
				cId = part.header('content-id'),
				type = part.header('content-type'),
				mimeType = type?.value.toLowerCase() || 'text/plain',
				// Everything outside of the signed part is not covered by the signature
				partial = part !== struct;
			if (cId || cd) {
				// if (cd && 'attachment' === cd.value) {
				let attachment = new AttachmentModel;
				attachment.mimeType = mimeType;
				attachment.fileName = decodeEncodedWords(cd?.params.filename || type?.params.name || '');
				attachment.fileNameExt = attachment.fileName.replace(/^.+(\.[a-z]+)$/, '$1');
				attachment.fileType = FileInfo.getType('', mimeType);
				attachment.url = part.dataUrl;
				attachment.estimatedSize = part.body.length;
/*
				attachment.contentLocation = '';
				attachment.folder = '';
				attachment.uid = '';
				attachment.mimeIndex = part.id;
*/
				attachment.cId = cId ? cId.value : '';
				if (cId && html) {
					let cid = 'cid:' + attachment.contentId(),
						found = html.includes(cid);
					attachment.isInline(found);
					attachment.isLinked(found);
					found && (html = html
						.replace('src="' + cid + '"', 'src="' + attachment.url + '"')
						.replace("src='" + cid + "'", "src='" + attachment.url + "'")
					);
				} else {
					message.attachments.push(attachment);
				}
			} else if ('multipart/signed' === mimeType) {
				let protocol = type.params.protocol?.toLowerCase();
				if ('application/pgp-signature' === protocol) {
					message.pgpSigned({
						partial,
						micAlg: type.params.micalg,
						bodyPart: part.parts[0],
						sigPart: part.parts[1]
					});
				} else if ('application/pkcs7-signature' === protocol?.replace('x-', '')) {
					message.smimeSigned({
						partial,
						micAlg: type.params.micalg,
						bodyPart: part,
						sigPart: part.parts[1], // For importing
						detached: true
					});
				}
			} else if ('application/pkcs7-mime' === mimeType.replace('x-', '')) {
				message.smimeSigned({
					partial,
					micAlg: type.params.micalg,
					bodyPart: part,
					detached: false
				});
			}
		});

		const text = struct.getByContentType('text/plain');
		message.plain(text ? text.body : '');
		message.html(html);
	} else {
		message.html('');
		message.plain(decodeText('utf-8', data).replace(/\r\n/g, '\n'));
	}

	// Encrypted or signed again
	if (message.plain().includes(BEGIN_PGP_MESSAGE)) {
		message.pgpEncrypted({ keyIds: [] });
	} else if (message.plain().includes(BEGIN_PGP_SIGNED)) {
		message.pgpSigned({});
	}
}
