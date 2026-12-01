import classNames from 'classnames';
import { DataUnavailable } from 'components/DataUnavailable';
import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import { SwitchRows } from '../../components/SwitchRows';
import { useSettingsHardening } from './hooks/useSettingsHardening';
import { SITE_HARDENING_SECTION_ID } from '../../sections';
import styles from './styles.module.css';

/**
 * Settings → Site hardening (Settings design, Figma 11057:273163): the WordPress
 * features attackers commonly exploit, each with its own switch, in one card
 * under the tab's own title. A failed read is the page banner's to report;
 * the card says "Data unavailable" above switches left neither on nor off.
 */
export const SettingsHardening = () => {
	const { landingRef, landed, switches, unavailable } =
		useSettingsHardening();

	return (
		<PageCard
			id={ SITE_HARDENING_SECTION_ID }
			ref={ landingRef }
			className={ classNames(
				styles.landingTarget,
				landed && styles.landed
			) }
		>
			{ unavailable && (
				<p className={ styles.status }>
					<DataUnavailable />
				</p>
			) }
			<SwitchRows
				edges
				rows={ switches.map( ( item ) => ( {
					key: item.key,
					Icon: item.Icon,
					title: item.title,
					description: item.description,
					onClick: item.unknown ? undefined : item.onToggle,
					control: (
						<Toggle
							active={ item.active }
							unknown={ item.unknown }
							disabled={ item.unknown }
							onClick={ item.onToggle }
							label={ item.title }
						/>
					),
				} ) ) }
			/>
		</PageCard>
	);
};
