import { CrawlControl } from './CrawlControl';
import { mountShadowApp } from 'lib/mountShadowApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountShadowApp( <CrawlControl />, {
	rootId: 'durabl-crawl-control-root',
	cssUrl: window.durabl?.crawlControlCssUrl,
} );
