import { UsersTable } from '../../../components/UsersTable';
import { usePasskeyUsers } from './hooks/usePasskeyUsers';

/**
 * The Passkeys tab's users table (Figma): each user's passkeys, password backup
 * and last sign-in, with the admin's two actions on a user who holds a passkey.
 */
export const PasskeyUsers = () => {
	const { table, columns, confirm } = usePasskeyUsers();

	return (
		<UsersTable
			columns={ columns }
			table={ table }
			confirm={
				confirm && {
					...confirm,
					body: confirm.body.map( ( line ) => (
						<p key={ line }>{ line }</p>
					) ),
				}
			}
		/>
	);
};
