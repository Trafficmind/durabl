import 'assets/reset.css';
import 'assets/tokens.css';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import { DdosProtection } from './DdosProtection';

mountShadowApp( <DdosProtection />, {
	rootId: 'durabl-ddos-protection-root',
	cssUrl: window.durabl?.ddosProtectionCssUrl,
} );
