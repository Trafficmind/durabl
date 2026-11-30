import { useDatabaseBackupsQuery } from './useDatabaseApi';

/**
 * The database operation running now, if any. One at a time across backups,
 * restores and find and replace (plan 2, the `db_tools` lock), so while one
 * runs every card's buttons that would start another are inert.
 *
 * @return {{operation: ?Object, busy: boolean, runs: Function}} the operation, and
 *         `runs( type, target? )` — whether it is that one
 */
export const useDatabaseOperation = () => {
	const operation = useDatabaseBackupsQuery().data?.operation ?? null;

	return {
		operation,
		busy: Boolean( operation ),
		runs: ( type, target ) =>
			Boolean( operation ) &&
			type === operation.type &&
			( undefined === target || target === operation.target ),
	};
};
