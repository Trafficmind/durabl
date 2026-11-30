import { createContext, useContext } from '@wordpress/element';

/**
 * What a backup is taken with — Tables to include, Compress, Skip log and cache
 * tables. Chosen on the Database backup card and saved with the schedule (plan
 * 2.3: a scheduled backup uses what the card held when the schedule was
 * saved), so the two cards share one draft, held by the tab's own hook.
 */
export const BackupOptionsContext = createContext( null );

/**
 * @return {{tables: string|string[], setTables: Function, compress: boolean, setCompress: Function, skipLogs: boolean, setSkipLogs: Function}} the shared draft
 */
export const useBackupOptions = () => useContext( BackupOptionsContext );
