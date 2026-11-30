import { UsersTable } from '../../../components/UsersTable';
import { useTwoFactorUsers } from './hooks/useTwoFactorUsers';

/**
 * The 2FA tab's users table (Figma): each user's method and last sign-in, and
 * "Reset 2FA" for a user who has a factor.
 */
export const TwoFactorUsers = () => {
	const { table, columns, confirm } = useTwoFactorUsers();

	return (
		<UsersTable columns={ columns } table={ table } confirm={ confirm } />
	);
};
