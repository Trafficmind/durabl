import { TruncatedLabel } from 'components/TruncatedLabel';

import { initialsOf } from './initials';
import styles from './styles.module.css';

/**
 * A user of the Activity tables: a round avatar with the initials, the name over
 * the email. A typed name no account has keeps the avatar and the name alone.
 *
 * @param {Object} props
 * @param {string} props.name    the account's display name, or the login typed
 * @param {string} [props.email] the account's email; none for an unknown name
 * @param {Node}   [props.badge] a tag after the name (Logged-in users' "Current session")
 */
export const UserCell = ( { name, email, badge } ) => (
	<span className={ styles.user }>
		<span className={ styles.avatar } aria-hidden="true">
			{ initialsOf( name ) }
		</span>
		<span className={ styles.identity }>
			<span className={ styles.nameLine }>
				<TruncatedLabel bare className={ styles.name } text={ name } />
				{ badge }
			</span>
			{ email && (
				<TruncatedLabel
					bare
					className={ styles.email }
					text={ email }
				/>
			) }
		</span>
	</span>
);
