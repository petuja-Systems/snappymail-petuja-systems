import { AskPopupView } from 'View/Popup/Ask';
import { SettingsUserStore } from 'Stores/User/Settings';

export const Passphrases = new WeakMap();

Passphrases.ask = async (key, sAskDesc, btnText) =>
	Passphrases.has(key)
		? {password:Passphrases.handle(key)/*, remember:false*/}
		: await AskPopupView.password(sAskDesc, btnText, 5);

const timeouts = new WeakMap();
// get/set accessor to control deletion after N minutes of inactivity
Passphrases.handle = (key, pass) => {
	const timeout = SettingsUserStore.keyPassForget();
	if (timeout && !timeouts.has(key)) {
		timeouts.set(key, (()=>Passphrases.delete(key)).debounce(timeout * 60000));
	}
	pass && Passphrases.set(key, pass);
	timeout && timeouts.get(key)();
	return Passphrases.get(key);
};
