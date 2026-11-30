import classNames from 'classnames';
import { __ } from 'lib/i18n';

import {
	LayoutGridIcon,
	ShieldCheckIcon,
	ScanSearchIcon,
	GlobeIcon,
	RadarIcon,
	FileStackIcon,
	FileSearchCornerIcon,
	FileUpIcon,
	TerminalIcon,
	CodeXmlIcon,
	ShieldAlertIcon,
	BracesIcon,
	DatabaseIcon,
	KeyRoundIcon,
	CoffeeIcon,
} from 'assets/icons';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';

import styles from './styles.module.css';

// Keyed by the exact seeded group description (Migration0001, data/owasp-groups.php)
// — a fixed, one-time-seeded list of 14 groups, never admin-editable. The label
// is the design's sentence-case name; an unknown group shows its stored name.
const GROUPS = {
	'Method Enforcement': {
		Icon: ShieldCheckIcon,
		label: __( 'Method enforcement' ),
	},
	'Scanner Detection': {
		Icon: ScanSearchIcon,
		label: __( 'Scanner detection' ),
	},
	'Protocol Enforcement': {
		Icon: GlobeIcon,
		label: __( 'Protocol enforcement' ),
	},
	'Protocol Attack': { Icon: RadarIcon, label: __( 'Protocol attack' ) },
	'Multipart Attack': {
		Icon: FileStackIcon,
		label: __( 'Multipart attack' ),
	},
	'LFI Attack': { Icon: FileSearchCornerIcon, label: __( 'LFI attack' ) },
	'Remote File Inclusion': {
		Icon: FileUpIcon,
		label: __( 'Remote file inclusion' ),
	},
	'Remote Command Execution': {
		Icon: TerminalIcon,
		label: __( 'Remote command execution' ),
	},
	'PHP Injection': { Icon: CodeXmlIcon, label: __( 'PHP injection' ) },
	'Generic Attack': { Icon: ShieldAlertIcon, label: __( 'Generic attack' ) },
	'XSS Filter': { Icon: BracesIcon, label: __( 'XSS filter' ) },
	'SQL Injection': { Icon: DatabaseIcon, label: __( 'SQL injection' ) },
	'Session Fixation': { Icon: KeyRoundIcon, label: __( 'Session fixation' ) },
	'Java Rules': { Icon: CoffeeIcon, label: __( 'Java rules' ) },
};

const OWASPRuleGroups = ( { groups, currentGroupId, onGroupChange } ) => (
	<PageCard contentClassName={ styles.card }>
		<button
			type="button"
			className={ classNames( styles.item, {
				[ styles.itemActive ]: currentGroupId === null,
			} ) }
			onClick={ () => onGroupChange( null ) }
		>
			<LayoutGridIcon size={ 18 } />
			<TruncatedLabel
				bare
				className={ styles.itemLabel }
				text={ __( 'All OWASP rule groups' ) }
			/>
		</button>

		{ groups.map( ( group ) => {
			const { Icon = ShieldAlertIcon, label = group.name } =
				GROUPS[ group.name ] ?? {};
			const isActive = String( currentGroupId ) === String( group.id );
			return (
				<button
					key={ group.id }
					type="button"
					className={ classNames( styles.item, {
						[ styles.itemActive ]: isActive,
					} ) }
					onClick={ () => onGroupChange( group.id ) }
				>
					<Icon size={ 18 } />
					<TruncatedLabel
						bare
						className={ styles.itemLabel }
						text={ label }
					/>
				</button>
			);
		} ) }
	</PageCard>
);

export default OWASPRuleGroups;
