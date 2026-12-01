import { __ } from 'lib/i18n';
import { useScrollToHash } from 'hooks/useScrollToHash';
import {
	DatabaseIcon,
	FileSearchIcon,
	FileTextIcon,
	ModuleGlobeIcon,
	MonitorCheckIcon,
	ScanTextIcon,
} from 'assets/icons';
import {
	useHardeningQuery,
	usePendingHardeningSwitches,
	useUpdateHardeningMutation,
} from '../../../hooks/useHardeningApi';
import { SITE_HARDENING_SECTION_ID } from '../../../sections';

// The design's six switches, in its order, with its icons (Figma 11057:273163).
const SWITCHES = [
	{
		key: 'hide_wp_version',
		Icon: FileSearchIcon,
		title: __( 'Hide WordPress version' ),
		description: __(
			'Remove the WordPress version number from public HTML to limit software version disclosure'
		),
	},
	{
		key: 'disable_file_editor',
		Icon: ModuleGlobeIcon,
		title: __( 'Block theme and plugin file editing' ),
		description: __(
			'Disable the built-in WordPress code editor to reduce accidental changes and unauthorized code editing'
		),
	},
	{
		key: 'protect_system_folders',
		Icon: FileTextIcon,
		title: __( 'Protect system folders' ),
		description: __(
			'Restrict direct access to PHP files in wp-includes and uploads to reduce the risk of malicious code execution'
		),
	},
	{
		key: 'disable_xmlrpc',
		Icon: DatabaseIcon,
		title: __( 'Disable XML-RPC' ),
		description: __(
			'Disable XML-RPC to reduce brute-force and pingback abuse. Keep it enabled if required by connected applications.'
		),
	},
	{
		key: 'disable_feeds',
		Icon: ScanTextIcon,
		title: __( 'Stop publishing RSS and Atom feeds' ),
		description: __(
			'Disable RSS and Atom feeds to reduce automated collection. Leave them enabled if your visitors use feed readers.'
		),
	},
	{
		key: 'remove_readme',
		Icon: MonitorCheckIcon,
		title: __( 'Delete readme.html from the site root' ),
		description: __(
			'Remove the default WordPress readme.html file to reduce publicly exposed software information'
		),
	},
];

/**
 * Settings → Site hardening: one switch per hardening measure, each saved on
 * its own as it is flipped. A switch whose value has not been read is shown
 * as neither on nor off, and does not write — flipping it would send the
 * opposite of a value nobody read. A switch still being saved ignores a further
 * click until the server has answered, so a double click cannot send the same
 * change twice. `unavailable` is a failed read, never one still loading.
 */
export const useSettingsHardening = () => {
	const query = useHardeningQuery();
	const mutation = useUpdateHardeningMutation();
	const saving = usePendingHardeningSwitches();
	const unknown = query.isLoading || query.isError;
	const landing = useScrollToHash(
		SITE_HARDENING_SECTION_ID,
		! query.isLoading
	);

	return {
		landingRef: landing.ref,
		landed: landing.landed,
		unavailable: query.isError,
		switches: SWITCHES.map( ( item ) => ( {
			...item,
			active: Boolean( query.data?.[ item.key ] ),
			unknown,
			onToggle: () => {
				if ( unknown || saving.has( item.key ) ) {
					return;
				}
				mutation.mutate( {
					[ item.key ]: ! query.data?.[ item.key ],
				} );
			},
		} ) ),
	};
};
