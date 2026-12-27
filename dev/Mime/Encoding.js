const
	QPDecodeParams = [/=([0-9A-F]{2})/gi, (...args) => String.fromCharCode(parseInt(args[1], 16))];

export const
	// https://datatracker.ietf.org/doc/html/rfc2045#section-6.8
	BDecode = atob,

	// https://datatracker.ietf.org/doc/html/rfc2045#section-6.7
	QPDecode = data => data.replace(/=\r?\n/g, '').replace(...QPDecodeParams),

	// https://datatracker.ietf.org/doc/html/rfc2047#section-4.1
	// https://datatracker.ietf.org/doc/html/rfc2047#section-4.2
	// encoded-word = "=?" charset "?" encoding "?" encoded-text "?="
	decodeEncodedWords = data =>
		// White space between two encoded words only folds the line
		data.replace(/\?=\s+=\?/g, '?==?').replace(/=\?([^?]+)\?(B|Q)\?(.+?)\?=/gi, (m, charset, encoding, text) => {
			try {
				text = 'B' == encoding.toUpperCase() ? BDecode(text) : QPDecode(text.replace(/_/g, ' '));
				return decodeText(charset, text) ?? m;
			} catch (e) {
				// Invalid base64
				return m;
			}
		})
	,

	// Mail data is a byte string: one character for each byte, like the result of atob()
	bytesToString = bytes => {
		let result = '';
		for (let i = 0; i < bytes.length; i += 8192) {
			result += String.fromCharCode(...bytes.subarray(i, i + 8192));
		}
		return result;
	},
	stringToBytes = data => Uint8Array.from(data, c => c.charCodeAt(0)),

	decodeText = (charset, data) => {
		try {
			// https://developer.mozilla.org/en-US/docs/Web/API/Encoding_API/Encodings
			return new TextDecoder(charset).decode(stringToBytes(data));
		} catch (e) {
			console.error({charset:charset,error:e});
			// Unknown charset
			return new TextDecoder().decode(stringToBytes(data));
		}
	};
