import { AiBotDetection } from './AiBotDetection';
import { mountShadowApp } from 'lib/mountShadowApp';
import datepickerCSS from '!!raw-loader!react-datepicker/dist/react-datepicker.css';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <AiBotDetection />, {
	rootId: 'durabl-ai-bot-detection-root',
	cssUrl: window.durabl?.aiBotDetectionCssUrl,
	extraRawCss: [ datepickerCSS ],
} );
