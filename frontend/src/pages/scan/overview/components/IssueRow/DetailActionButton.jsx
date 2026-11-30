import { Button } from 'components/Button';

// A finding's actions are cells of the button set (Figma 10951:93180, size s):
// the file actions accent main, Mark as fixed accent minor, Delete file
// critical minor.
const VARIANT = {
	primary: 'primary',
	secondary: 'subtle',
	danger: 'critical',
};

export const DetailActionButton = ( { action, onClick } ) => (
	<Button
		variant={ VARIANT[ action.variant ] ?? 'primary' }
		onClick={ onClick }
	>
		{ action.label }
	</Button>
);
