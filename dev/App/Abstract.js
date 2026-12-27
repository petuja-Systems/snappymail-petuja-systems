import ko from 'ko';

import { logoutLink } from 'Common/Links';
import { i18nToNodes, initOnStartOrLangChange } from 'Common/Translator';

import { arePopupsVisible } from 'Knoin/Knoin';

import { LanguageStore } from 'Stores/Language';
import { initResponsiveState } from 'Stores/Theme';

import { SelectComponent } from 'Component/Select';
import { CheckboxComponent } from 'Component/Checkbox';

export class AbstractApp {
	/**
	 * @param {RemoteStorage|AdminRemoteStorage} Remote
	 */
	constructor(Remote) {
		this.Remote = Remote;
	}

	logoutReload(url) {
		arePopupsVisible(false);
		url = url || logoutLink();
		if (location.href !== url) {
			setTimeout(() => location.href = url, 100);
		} else {
			rl.route.reload();
		}
		// this does not work due to ViewModelClass.__builded = true;
//		rl.settings.set('Auth', false);
//		rl.app.start();
	}

	bootstart() {
		const register = (name, ClassObject) => ko.components.register(name, {
				template: { element: ClassObject.name },
				viewModel: {
					createViewModel: (params, componentInfo) => {
						params = params || {};
						i18nToNodes(componentInfo.element);
						return new ClassObject(params);
					}
				}
			});
		register('Select', SelectComponent);
		register('Checkbox', CheckboxComponent);

		// The tabs of the dialogs are labels of hidden radio buttons
		const tab = '.tabs > label[role="tab"]',
			updateTabs = () => document.querySelectorAll(tab).forEach(label =>
				label.setAttribute('aria-selected', !!label.control?.checked));
		addEventListener('change', event => event.target.matches?.('.tabs > input') && updateTabs());
		addEventListener('rl-vm-visible', updateTabs);
		addEventListener('keydown', event => {
			if (['Enter', ' '].includes(event.key) && event.target.matches?.(tab)) {
				event.preventDefault();
				event.target.click();
			}
		});

		initOnStartOrLangChange();

		LanguageStore.populate();
		initResponsiveState();

		this.start();
	}
}
