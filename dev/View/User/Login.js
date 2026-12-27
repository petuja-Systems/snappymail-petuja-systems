import { Notifications } from 'Common/Enums';
import { ClientSideKeyNameLastSignMe } from 'Common/EnumsUser';
import { Settings, SettingsGet } from 'Common/Globals';
import { i18n, getNotification, translatorReload, convertLangName } from 'Common/Translator';
import { addObservablesTo, addComputablesTo, addSubscribablesTo } from 'External/ko';

import { LanguageStore } from 'Stores/Language';

import * as Local from 'Storage/Client';

import Remote from 'Remote/User/Fetch';

import { staticLink } from 'Common/Links';
import { showScreenPopup } from 'Knoin/Knoin';
import { AbstractViewLogin } from 'Knoin/AbstractViews';

import { LanguagesPopupView } from 'View/Popup/Languages';
import {
	completeLoginRequestData,
	LoginStep,
	nextSignMeValue,
	parseLoginResponse
} from './LoginFlow.mjs';

const
	PetujaEmailPublicSourceBaseUrl = 'https://github.com/petuja-Systems/snappymail-petuja-systems/tree/petuja-email-v',
	SignMeOff = 0,
	SignMeOn = 1,
	SignMeUnused = 2;

function countAsciiDigits(value) {
	let count = 0;
	for (let index = 0; index < value.length; index++) {
		const code = value.charCodeAt(index);
		if (48 <= code && 57 >= code) {
			count++;
		}
	}
	return count;
}

export class LoginUserView extends AbstractViewLogin {
	constructor() {
		super();

		// Keep the branding asset version-aware without changing login submission behavior.
		this.loginLogoUrl = staticLink('images/petuja-systems-logo.svg');
		this.petujaEmailVersion = Settings.app('petujaEmailVersion') || '';
		this.petujaEmailSnappyMailVersion = Settings.app('petujaEmailSnappyMailVersion') || '';
		this.petujaEmailSourceUrl = this.petujaEmailVersion
			? PetujaEmailPublicSourceBaseUrl + encodeURIComponent(this.petujaEmailVersion)
			: '';

		addObservablesTo(this, {
			loadingDesc: SettingsGet('loadingDescription'),

			email: SettingsGet('DevEmail'),
			password: SettingsGet('DevPassword'),
			signMe: false,

			emailError: false,
			passwordError: false,
			loginStep: LoginStep.Primary,
			factorCode: '',
			factorMode: 'authenticator',
			factorCodeSelectionStart: 0,
			factorCodeSelectionEnd: 0,
			factorCodeFocused: false,
			factorCodeError: '',

			submitRequest: false,
			submitError: '',
			submitErrorAdditional: '',

			langRequest: false,

			signMeType: SignMeUnused
		});

		this.allowLanguagesOnLogin = !!SettingsGet('allowLanguagesOnLogin');

		this.language = LanguageStore.language;
		this.languages = LanguageStore.languages;

		this.bSendLanguage = false;
		this.loginErrorRevision = 0;
		this.challengeState = null;
		this.activeRequest = '';
		this.requestRevision = 0;
		this.focusRevision = 0;
		this.loginComplete = false;

		addComputablesTo(this, {

			languageFullName: () => convertLangName(this.language()),
			factorCodeActiveIndex: () => Math.min(this.factorCodeSelectionStart(), 5),
			factorSubmitEnabled: () => !this.submitRequest()
				&& ('authenticator' === this.factorMode()
					? /^[0-9]{6}$/.test(String(this.factorCode() || ''))
					: Boolean(this.factorCode())),
			signMeVisibility: () => SignMeUnused !== this.signMeType()
		});

		addSubscribablesTo(this, {
			email: () => this.emailError(false),

			password: () => this.passwordError(false),

			submitError: value => value || this.submitErrorAdditional(''),

			signMeType: iValue => this.signMe(SignMeOn === iValue),

			language: value => {
				const loginErrorRevision = this.loginErrorRevision;
				this.langRequest(true);
				translatorReload(value).then(
					() => {
						this.langRequest(false);
						// Preserve a newer server error received while the language was loading.
						if (loginErrorRevision === this.loginErrorRevision) {
							this.submitError('');
							this.submitErrorAdditional('');
						}
						this.bSendLanguage = true;
					},
					() => this.langRequest(false)
				);
			}
		});

		if (SettingsGet('AdditionalLoginError') && !this.submitError()) {
			this.submitError(SettingsGet('AdditionalLoginError'));
		}

	}

	hideError() {
		this.submitError('');
	}

	toggleSignMe() {
		this.signMe(nextSignMeValue(this.signMe(), this.submitRequest()));
	}

	switchFactorMode() {
		if (LoginStep.Factor !== this.loginStep() || this.submitRequest() || !this.challengeState) {
			return false;
		}

		const nextMode = 'authenticator' === this.factorMode() ? 'recovery' : 'authenticator';
		this.resetFactorCode();
		this.submitError('');
		this.submitErrorAdditional('');
		this.formError(false);
		this.factorMode(nextMode);
		this.focusLoginInput('recovery' === nextMode ? 'login-recovery-code' : 'login-factor-code', LoginStep.Factor);
		return false;
	}

	resetFactorCode() {
		this.viewModelDom?.querySelectorAll('.login-factor-slot-value').forEach(value => {
			value.getAnimations?.().forEach(animation => animation.cancel());
		});
		const input = this.viewModelDom?.querySelector('#login-factor-code');
		if (input) {
			input.value = '';
			input.setSelectionRange(0, 0);
		}
		this.factorCode('');
		this.factorCodeError('');
		this.factorCodeSelectionStart(0);
		this.factorCodeSelectionEnd(0);
		this.factorCodeFocused(false);
	}

	updateFactorCode(self, event) {
		const input = event?.target;
		if ('login-factor-code' !== input?.id) {
			return;
		}

		const rawValue = String(input.value || ''),
			rawStart = Number.isInteger(input.selectionStart) ? input.selectionStart : rawValue.length,
			rawEnd = Number.isInteger(input.selectionEnd) ? input.selectionEnd : rawStart,
			previous = String(this.factorCode() || ''),
			code = rawValue.replace(/[^0-9]/g, '').slice(0, 6),
			start = Math.min(code.length, countAsciiDigits(rawValue.slice(0, rawStart))),
			end = Math.min(code.length, countAsciiDigits(rawValue.slice(0, rawEnd)));

		input.value = code;
		input.setSelectionRange(start, end);
		this.factorCode(code);
		this.factorCodeError('');
		this.formError(false);
		this.syncFactorCodeSelection(this, {target: input});
		this.animateFactorCodeDigits(input, previous, code);
	}

	clearFactorCodeError(self, event) {
		this.factorCodeError('');
		this.formError(false);
		this.syncFactorCodeSelection(this, event);
	}

	updateRecoveryCode(self, event) {
		const input = event?.target;
		if ('login-recovery-code' !== input?.id) {
			return;
		}

		// Keep button readiness in sync with the raw, unrestricted recovery value.
		this.factorCode(input.value);
		this.clearFactorCodeError();
	}

	animateFactorCodeDigits(input, previous, code) {
		if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
			return;
		}

		const values = input.parentElement?.querySelectorAll('.login-factor-slot-value');
		if (!values) {
			return;
		}

		let order = 0;
		for (let index = 0; index < 6; index++) {
			if (!code.charAt(index) || code.charAt(index) === previous.charAt(index)) {
				continue;
			}

			const value = values[index];
			if ('function' !== typeof value?.animate) {
				continue;
			}

			value.getAnimations?.().forEach(animation => animation.cancel());
			value.animate([
				{opacity: 0, transform: 'translateY(-0.45em)'},
				{opacity: 1, transform: 'translateY(0)'}
			], {
				duration: 300,
				// Stagger pasted digits only, and keep each one hidden until its turn.
				delay: 28 * order++,
				fill: 'backwards',
				easing: 'cubic-bezier(0.22, 1, 0.36, 1)'
			});
		}
	}

	syncFactorCodeSelection(self, event) {
		const input = event?.target;
		if (!input || !['login-factor-code', 'login-recovery-code'].includes(input.id)) {
			return;
		}

		const maximum = 'login-factor-code' === input.id ? 6 : String(input.value || '').length,
			start = Number.isInteger(input.selectionStart) ? input.selectionStart : 0,
			end = Number.isInteger(input.selectionEnd) ? input.selectionEnd : start;
		this.factorCodeSelectionStart(Math.min(maximum, Math.max(0, start)));
		this.factorCodeSelectionEnd(Math.min(maximum, Math.max(start, end)));
	}

	focusFactorCode(self, event) {
		this.factorCodeFocused(true);
		this.syncFactorCodeSelection(this, event);
	}

	blurFactorCode() {
		this.factorCodeFocused(false);
	}

	submitFactorCodeOnEnter(self, event) {
		if ('Enter' !== event?.key || event.isComposing || event.altKey || event.ctrlKey
			|| event.metaKey || event.shiftKey) {
			return true;
		}

		event.preventDefault();
		return this.submitCommand(this, event);
	}

	positionFactorCodeCaret(self, event) {
		const input = event?.currentTarget;
		if ('login-factor-code' !== input?.id || 1 !== event.detail) {
			this.syncFactorCodeSelection(this, event);
			return;
		}

		const slots = [...(input.parentElement?.querySelectorAll('.login-factor-slot') || [])];
		if (6 !== slots.length || !slots[0].getClientRects().length) {
			return;
		}

		let position = event.clientX < slots[0].getBoundingClientRect().left ? 0 : 6;
		for (let index = 0; index < slots.length; index++) {
			const bounds = slots[index].getBoundingClientRect();
			if (event.clientX >= bounds.left && event.clientX <= bounds.right) {
				position = index + (event.clientX >= (bounds.left + bounds.right) / 2 ? 1 : 0);
				break;
			}
			if (event.clientX < bounds.left) {
				position = index;
				break;
			}
		}
		setTimeout(() => {
			if (input.isConnected && document.activeElement === input
				&& LoginStep.Factor === this.loginStep() && 'authenticator' === this.factorMode()) {
				const caret = Math.min(position, input.value.length);
				// Mobile browsers close their paste menu whenever the selection is set again.
				if (caret !== input.selectionStart || caret !== input.selectionEnd) {
					input.setSelectionRange(caret, caret);
				}
				this.syncFactorCodeSelection(this, {target: input});
			}
		}, 0);
	}

	submitCommand(self, event) {
		const target = event?.target,
			form = 'FORM' === target?.nodeName ? target : target?.form;
		if (!form || 'FORM' !== form.nodeName || this.submitRequest() || this.loginComplete) {
			return false;
		}

		const step = this.loginStep(),
			isPrimary = LoginStep.Primary === step,
			email = this.email().trim();
		if (isPrimary) {
			this.email(email);
			this.emailError(!email);
			this.passwordError(!this.password());
		}

		const formValid = isPrimary ? form.reportValidity() : form.checkValidity(),
			code = isPrimary ? '' : String(this.factorCode() || ''),
			codeValid = isPrimary || ('authenticator' === this.factorMode()
				? /^[0-9]{6}$/.test(code)
				: Boolean(code)),
			hasChallenge = Boolean(this.challengeState?.id),
			valid = formValid && (isPrimary
			? Boolean(email && this.password())
			: Boolean(codeValid && hasChallenge));

		if (!isPrimary) {
			const input = form.querySelector('recovery' === this.factorMode()
				? '#login-recovery-code' : '#login-factor-code');
			this.factorCodeError(formValid ? '' : (input?.validationMessage || ''));
		}
		this.formError(isPrimary && !valid);
		if (!valid) {
			if (!isPrimary) {
				this.focusLoginInput(
					'recovery' === this.factorMode() ? 'login-recovery-code' : 'login-factor-code', LoginStep.Factor);
			}
			return false;
		}

		const data = new FormData();
		data.set('Email', isPrimary ? email : this.email());
		data.set('Password', this.password());

		completeLoginRequestData(data, {
			step,
			language: this.bSendLanguage ? this.language() : '',
			signMe: this.signMe(),
			challenge: isPrimary ? '' : this.challengeState.id,
			code
		});

		const requestType = isPrimary ? 'begin' : 'verify',
			requestRevision = ++this.requestRevision;
		this.activeRequest = requestType;
		this.submitRequest(true);
		Remote.request(isPrimary ? 'TwoFactorLoginBegin' : 'TwoFactorLoginVerify',
			(iError, oData) => this.handleLoginResponse(requestRevision, requestType, iError, oData),
			data
		);

		if (isPrimary) {
			Local.set(ClientSideKeyNameLastSignMe, this.signMe() ? '-1-' : '-0-');
		}

		return false;
	}

	handleLoginResponse(requestRevision, requestType, error, response) {
		if (requestRevision !== this.requestRevision || requestType !== this.activeRequest) {
			if ('begin' === requestType && !error) {
				const staleResult = parseLoginResponse(response);
				if ('factor' === staleResult.type
					&& staleResult.challenge.id !== this.challengeState?.id) {
					this.abortChallenge(staleResult.challenge);
				}
			}
			return;
		}

		const result = error ? {type: 'invalid'} : parseLoginResponse(response),
			acceptedResult = ('begin' === requestType && ['factor', 'authenticated'].includes(result.type))
				|| ('verify' === requestType && 'authenticated' === result.type),
			loginError = error || (acceptedResult ? 0 : Notifications.AuthError);
		if (requestRevision !== this.requestRevision || requestType !== this.activeRequest) {
			return;
		}

		this.activeRequest = '';
		this.submitRequest(false);
		if (loginError) {
			this.showLoginError(loginError, response, requestType);
		} else if ('begin' === requestType && 'factor' === result.type) {
			this.challengeState = result.challenge;
			this.resetFactorCode();
			this.factorMode('authenticator');
			this.submitError('');
			this.submitErrorAdditional('');
			this.formError(false);
			this.loginStep(LoginStep.Factor);
			this.focusLoginInput('login-factor-code', LoginStep.Factor);
		} else if ('authenticated' === result.type) {
			this.completeLogin(result.appData);
		} else {
			this.showLoginError(Notifications.AuthError, response, requestType);
		}
	}

	showLoginError(error, response, requestType) {
		this.loginErrorRevision++;
		if (Notifications.InvalidInputArgument == error) {
			error = Notifications.AuthError;
		}
		this.submitError(getNotification(error, response?.message, Notifications.UnknownError));
		this.submitErrorAdditional(response?.messageAdditional || response?.message);
		if ('verify' === requestType && Notifications.AuthError == error) {
			this.submitError(i18n('recovery' === this.factorMode()
				? 'SETTINGS_SECURITY/TFA_CODE_REJECTED' : 'LOGIN/TWO_FACTOR_CODE_REJECTED'));
		}
		this.formError(true);
		if ('verify' === requestType) {
			this.resetFactorCode();
			this.focusLoginInput(
				'recovery' === this.factorMode() ? 'login-recovery-code' : 'login-factor-code', LoginStep.Factor);
		} else {
			// The disabled field lost the focus during the request
			this.focusLoginInput('login-password', LoginStep.Primary);
		}
	}

	completeLogin(appData) {
		if (this.loginComplete) {
			return;
		}
		this.loginComplete = true;
		this.challengeState = null;
		this.password('');
		this.resetFactorCode();
		this.factorMode('authenticator');
		this.email('');
		this.loginStep(LoginStep.Primary);
		rl.setData(appData);
	}

	backToPrimary() {
		if (LoginStep.Factor !== this.loginStep() || this.submitRequest() || !this.challengeState) {
			return false;
		}

		const challenge = this.challengeState,
			data = new FormData();
		data.set('Account', challenge.account);
		data.set('Challenge', challenge.id);
		this.resetFactorCode();
		this.password('');
		this.factorMode('authenticator');
		this.activeRequest = 'abort';
		const requestRevision = ++this.requestRevision;
		this.submitRequest(true);
		Remote.request('TwoFactorLoginAbort', () => {
			if (requestRevision !== this.requestRevision || 'abort' !== this.activeRequest) {
				return;
			}
			this.activeRequest = '';
			this.submitRequest(false);
			this.challengeState = null;
			this.loginStep(LoginStep.Primary);
			this.emailError(false);
			this.passwordError(false);
			this.submitError('');
			this.submitErrorAdditional('');
			this.formError(false);
			this.focusLoginInput('login-password', LoginStep.Primary);
		}, data);
		return false;
	}

	abortChallenge(challenge, callback = () => {}) {
		const data = new FormData();
		data.set('Account', challenge.account);
		data.set('Challenge', challenge.id);
		Remote.request('TwoFactorLoginAbort', callback, data);
	}

	focusLoginInput(id, step) {
		const focusRevision = ++this.focusRevision;
		setTimeout(() => {
			if (focusRevision === this.focusRevision && step === this.loginStep()
				&& !this.submitRequest()) {
				this.viewModelDom?.querySelector('#' + id)?.focus();
			}
		}, 0);
	}

	onBuild(dom) {
		super.onBuild(dom);
		this.viewModelDom = dom;

		let signMe = SettingsGet('signMe');
		switch (signMe) {
			case SignMeOff:
			case SignMeOn:
				switch (Local.get(ClientSideKeyNameLastSignMe)) {
					case '-1-':
						signMe = SignMeOn;
						break;
					case '-0-':
						signMe = SignMeOff;
						break;
					// no default
				}
				this.signMeType(signMe);
				break;
			default:
				this.signMeType(SignMeUnused);
				break;
		}
	}

	onShow() {
		super.onShow();
		this.loginComplete = false;
		const problem = SettingsGet('authProblem');
		if (problem && Notifications.RequestAborted != problem) {
			this.submitError(i18n('GLOBAL/MAILBOX_UNAVAILABLE'));
			this.submitErrorAdditional(getNotification(problem));
			this.formError(true);
		}
	}

	onHide() {
		if (this.challengeState && !this.submitRequest()) {
			this.abortChallenge(this.challengeState);
		}
		this.requestRevision++;
		this.focusRevision++;
		this.activeRequest = '';
		this.submitRequest(false);
		this.challengeState = null;
		this.password('');
		this.resetFactorCode();
		this.factorMode('authenticator');
		this.email('');
		this.loginStep(LoginStep.Primary);
		super.onHide();
	}

	selectLanguage() {
		if (!this.submitRequest() && !this.langRequest() && LoginStep.Primary === this.loginStep()) {
			showScreenPopup(LanguagesPopupView, [this.language, this.languages(), LanguageStore.userLanguage()]);
		}
	}
}
