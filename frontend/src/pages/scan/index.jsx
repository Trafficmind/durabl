import { ScanOverview } from './overview/ScanOverview';
import { ScanSettings } from './settings/ScanSettings';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

const subpage = new URLSearchParams( window.location.search ).get( 'subpage' );

const view = subpage === 'settings' ? <ScanSettings /> : <ScanOverview />;

mountShadowApp( view, {
	rootId: 'durabl-scan-root',
	cssUrl: window.durabl?.scanCssUrl,
} );
