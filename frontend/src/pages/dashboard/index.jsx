import { Dashboard } from './Dashboard';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Dashboard />, {
	rootId: 'durabl-dashboard-root',
	cssUrl: window.durabl?.dashboardCssUrl,
} );
