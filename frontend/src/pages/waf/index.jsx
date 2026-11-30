import { Waf } from './Waf';
import { mountShadowApp } from 'lib/mountShadowApp';
import datepickerCSS from '!!raw-loader!react-datepicker/dist/react-datepicker.css';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <Waf />, {
	rootId: 'durabl-waf-root',
	cssUrl: window.durabl?.wafCssUrl,
	extraRawCss: [ datepickerCSS ],
} );
