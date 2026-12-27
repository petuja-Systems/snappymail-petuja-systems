import ko from 'ko';

import Remote from 'Remote/Admin/Fetch';
import { forEachObjectEntry } from 'Common/Utils';
import { SettingsAdmin } from 'Common/Globals';
import { LanguageStore } from 'Stores/Language';
import { getErrorMessage } from 'Common/Translator';

export class AdminSettingsConfig /*extends AbstractViewSettings*/ {

	constructor() {
		this.config = ko.observableArray();
		this.search = ko.observable('');
		this.changed = new Set;
		this.saved = ko.observable(false).extend({ falseTimeout: 5000 });

		this.search.subscribe(value => {
			const v = value.toLowerCase(),
				qsa = (node, selector, fn) => node.querySelectorAll(selector).forEach(fn),
				match = node => node.textContent.toLowerCase().includes(v);
			if (v.length) {
				qsa(this.viewModelDom, 'tbody', tbody => {
					let show = match(tbody.querySelector('th'));
					if (show) {
						qsa(tbody, '[hidden]', n => n.hidden = false);
					} else {
						qsa(tbody, 'tbody td:first-child', td => {
							let hide = !match(td);
							show = show || !hide;
//							td.closest('tr').hidden = hide;
							td.parentNode.hidden = hide;
						});
					}
					tbody.hidden = !show;
				});
			} else {
				qsa(this.viewModelDom, 'table [hidden]', n => n.hidden = false);
			}
		});
	}

	beforeShow() {
		Remote.request('AdminSettingsGet', (iError, data) => {
			if (!iError) {
				const cfg = [],
					getInputType = (value, pass, lines) => {
						switch (typeof value)
						{
						case 'boolean': return 'checkbox';
						case 'number': return 'number';
						}
						// A line break gets lost in an input
						return pass ? 'password' : (lines || value?.includes?.('\n') ? 'textarea' : 'text');
					};
				forEachObjectEntry(data.Result, (key, items) => {
					const section = {
						name: key,
						items: []
					};
					forEachObjectEntry(items, (skey, item) => {
						if ('language' === skey) {
							item[2] = ('webmail' === key) ? LanguageStore.languages : SettingsAdmin('languages');
						}
						'admin_password' === skey ||
						section.items.push({
							key: `config[${key}][${skey}]`,
							name: skey,
							value: item[0],
							type: getInputType(item[0], skey.includes('password'), 'mysql_ssl_ca' === skey),
							comment: item[1],
							options: item[2]
						});
					});
					cfg.push(section);
				});
				this.config(cfg);
				this.changed.clear();
			}
		});
	}

	markChanged(self, event) {
		self.changed.add(event.target.name);
		return true;
	}

	saveConfig(form) {
		// Only what was edited: an input can change a value that it cannot show
		const data = new FormData(form),
			changed = [...this.changed],
			config = {};
		this.config.forEach(section => {
			section.items.forEach(item => {
				if (!changed.includes(item.key)) {
					return;
				}
				config[section.name] = config[section.name] || {};
				let value = data.get(item.key);
				switch (item.type) {
					case 'checkbox':
						value = 'on' == value;
						break;
					case 'number':
						value = parseFloat(value);
						break;
				}
				config[section.name][item.name] = value;
			})
		});
		Remote.post('AdminSettingsSet', null, {config:config}).then(result => {
			if (result.Result) {
				changed.forEach(key => this.changed.delete(key));
				this.saved(true);
			}
		}).catch(error => alert(getErrorMessage(error.code, error)));
	}
}
