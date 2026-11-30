import classNames from 'classnames';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { CheckFailedIcon, CheckPassedIcon } from 'assets/icons';
import {
	CheckState,
	useSecurityChecksCard,
} from './hooks/useSecurityChecksCard';

import styles from './security-checks-card.module.css';

const STATE_LABELS = {
	[ CheckState.PASS ]: __( 'Passed' ),
	[ CheckState.FAIL ]: __( 'Failed' ),
	[ CheckState.UNKNOWN ]: __( 'Not determined' ),
	[ CheckState.NOT_APPLICABLE ]: __( 'Not applicable' ),
};

/**
 * Every check of the last SSL Labs assessment, by group.
 * A check SSL Labs could not decide is shown as undetermined, never as a pass,
 * and one that does not apply to these certificates is marked as such and not counted.
 * Before the first check every check is undetermined.
 */
export const SecurityChecksCard = () => {
	const {
		passed,
		total,
		showsCount,
		unavailable,
		isLoading,
		showsNoData,
		groups,
	} = useSecurityChecksCard();

	return (
		<PageCard
			title={ __( 'Security checks' ) }
			padding="none"
			className={ styles.card }
			headClassName={ styles.head }
			contentClassName={ styles.body }
			actions={
				showsCount && (
					<span className={ styles.count }>
						{ createInterpolateElement(
							sprintf(
								/* translators: 1: checks passed, 2: checks in total */
								__( '<strong>%1$d</strong> of %2$d passed' ),
								passed,
								total
							),
							{ strong: <strong /> }
						) }
					</span>
				)
			}
			unavailable={ unavailable }
		>
			{ showsNoData && (
				<NoData
					isLoading={ isLoading }
					unavailable={ unavailable }
					unavailableText={ __(
						'The SSL security test report is currently unavailable'
					) }
				/>
			) }
			{ ! showsNoData &&
				groups.map( ( group ) => (
					<section key={ group.key } className={ styles.group }>
						<h3 className={ styles.groupTitle }>{ group.title }</h3>
						<ul className={ styles.list }>
							{ group.items.map( ( item ) => (
								<li
									key={ item.key }
									className={ classNames(
										styles.item,
										item.reason && styles.itemWithReason
									) }
								>
									<span className={ styles.label }>
										{ item.label }
										{ item.reason && (
											<span className={ styles.reason }>
												{ item.reason }
											</span>
										) }
									</span>
									<span
										className={ classNames(
											styles.state,
											styles[ item.state ]
										) }
										title={ STATE_LABELS[ item.state ] }
										aria-label={
											STATE_LABELS[ item.state ]
										}
										role="img"
									>
										{ CheckState.PASS === item.state && (
											<CheckPassedIcon
												size={ 20 }
												strokeWidth={ 1.6 }
											/>
										) }
										{ CheckState.FAIL === item.state && (
											<CheckFailedIcon
												size={ 20 }
												strokeWidth={ 1.6 }
											/>
										) }
										{ CheckState.UNKNOWN === item.state &&
											'—' }
										{ CheckState.NOT_APPLICABLE ===
											item.state && __( 'N/A' ) }
									</span>
								</li>
							) ) }
						</ul>
					</section>
				) ) }
		</PageCard>
	);
};
