import { Tools } from './Tools';
import { mountApp } from 'lib/mountApp';
import { aliasedTabSearch, movedTabUrl } from './movedTab';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';
// react-select's own class names, for the Database tab's table and column
// pickers (the shadow pages inject the same file into their shadow root).
import 'components/MultiSelect/MultiSelect.css';

// A bookmark or an older link to a tab that moved to Settings goes there
// instead of falling back to Live Traffic.
const moved = movedTabUrl(
	window.location.search,
	window.durabl?.adminUrls?.settings
);

// A link to a tab that became a section of another (IP Detection → Settings)
// opens that tab; the hash stays, so the section still scrolls into view.
const aliased = aliasedTabSearch( window.location.search );

if ( moved ) {
	window.location.replace( moved );
} else {
	if ( aliased ) {
		window.history.replaceState(
			window.history.state,
			'',
			aliased + window.location.hash
		);
	}
	mountApp( <Tools />, { rootId: 'durabl-tools-root' } );
}
