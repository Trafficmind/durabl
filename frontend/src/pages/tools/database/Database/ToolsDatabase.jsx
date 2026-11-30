import { BackupSchedule } from '../components/BackupSchedule';
import { ChangeHistory } from '../components/ChangeHistory';
import { DatabaseBackup } from '../components/DatabaseBackup';
import { DatabaseStorage } from '../components/DatabaseStorage';
import { FilesOnDisk } from '../components/FilesOnDisk';
import { FindReplace } from '../components/FindReplace';
import { StoredBackups } from '../components/StoredBackups';
import { BackupOptionsContext } from '../backupOptions';
import { useToolsDatabase } from './hooks/useToolsDatabase';
import styles from './styles.module.css';

export const ToolsDatabase = () => {
	const { backupOptions } = useToolsDatabase();

	return (
		<BackupOptionsContext.Provider value={ backupOptions }>
			<div className={ styles.cards }>
				<FilesOnDisk />
				<DatabaseStorage />
				<DatabaseBackup />
				<BackupSchedule />
				<StoredBackups />
				<FindReplace />
				<ChangeHistory />
			</div>
		</BackupOptionsContext.Provider>
	);
};
