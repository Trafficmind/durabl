import { Note } from 'components/Note';

import styles from './styles.module.css';

// The design's message (Figma 11292:96830): a caution, or an info with a title
// over secondary text, the icon at the top either way.
export const OriginMessage = ( { tone = 'caution', title, children } ) => (
	<Note
		tone={ tone }
		fill
		description={ title ? children : undefined }
		className={ styles.message }
	>
		{ title ? title : children }
	</Note>
);
