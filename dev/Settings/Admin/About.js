import ko from 'ko';
import { Settings } from 'Common/Globals';
import { addObservablesTo } from 'External/ko';
import Remote from 'Remote/Admin/Fetch';

export class AdminSettingsAbout /*extends AbstractViewSettings*/ {
	constructor() {
		this.productVersion = Settings.app('petujaEmailVersion') || '';
		this.version = Settings.app('petujaEmailSnappyMailVersion') || Settings.app('version');
		this.phpextensions = ko.observableArray();

		addObservablesTo(this, {
			php64: true,
			load1: 0,
			load5: 0,
			load15: 0
		});
	}

	onBuild() {
//	beforeShow() {
		Remote.request('AdminInfo', (iError, data) => {
			data = data?.Result;
			if (!iError && data) {
				this.load1(data.system.load?.[0]);
				this.load5(data.system.load?.[1]);
				this.load15(data.system.load?.[2]);
				this.phpextensions(data.php);
				this.php64(data.php[1].loaded);
			}
		});
	}

	clearCache() {
		Remote.request('AdminClearCache');
	}
}
