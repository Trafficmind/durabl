import { createInterpolateElement } from '@wordpress/element';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { CheckLucideIcon, DownloadIcon } from 'assets/icons';
import { __, sprintf } from 'lib/i18n';
import { usePlanReceipt } from './hooks/usePlanReceipt';
import styles from './styles.module.css';

/**
 * Payment successful (Plans design, Figma 12120:369348): one 532px card in the
 * middle of the page — the green check, the heading, the site the purchase is
 * active on, what was paid, how and when the next payment falls in a grey box,
 * then Open Dashboard and Download invoice. A trial and a plan change are worded
 * as such.
 *
 * @param {Object} props
 * @param {Object} props.receipt `receiptFrom()`'s answer, or a change's order
 */
export const PlanReceipt = ( { receipt } ) => {
	const view = usePlanReceipt( receipt );

	return (
		<div className={ styles.wrap }>
			<PageCard padding="none" rounded contentClassName={ styles.card }>
				<div className={ styles.top }>
					<span className={ styles.ok } aria-hidden="true">
						<CheckLucideIcon size={ 24 } strokeWidth={ 2 } />
					</span>
					<div className={ styles.heading }>
						<h2>{ view.title }</h2>
						<p>
							{ createInterpolateElement(
								sprintf(
									/* translators: %s: the site's host, e.g. "example.com". */
									__(
										'Your purchase is now active on <host>%s</host>'
									),
									view.host
								),
								{
									host: <span className={ styles.host } />,
								}
							) }
						</p>
					</div>
				</div>

				<dl className={ styles.rows }>
					{ view.lines.map( ( line ) => (
						<div key={ line.key } className={ styles.row }>
							<dt>{ line.name }</dt>
							<dd>{ line.amount }</dd>
						</div>
					) ) }
					{ view.discount && (
						<div
							className={ `${ styles.row } ${ styles.discount }` }
						>
							<dt>{ __( 'Premium bundle' ) }</dt>
							<dd>{ view.discount }</dd>
						</div>
					) }
					{ /* The credit for unused time: its amount alone in green, as
					     the checkout's summary (Figma 13306:128596). */ }
					{ view.unused && (
						<div className={ styles.row }>
							<dt>{ view.unusedLabel }</dt>
							<dd className={ styles.discount }>
								{ view.unused }
							</dd>
						</div>
					) }
					{ view.vat && (
						<div className={ styles.row }>
							<dt>{ view.vatLabel }</dt>
							<dd>{ view.vat }</dd>
						</div>
					) }
					{ view.credit && (
						<div
							className={ `${ styles.row } ${ styles.discount }` }
						>
							<dt>{ __( 'Account credit' ) }</dt>
							<dd>{ view.credit }</dd>
						</div>
					) }
					<div className={ `${ styles.row } ${ styles.total }` }>
						<dt>{ view.totalLabel }</dt>
						<dd>{ view.total }</dd>
					</div>
					{ view.paymentMethod && (
						<div className={ `${ styles.row } ${ styles.method }` }>
							<dt>{ __( 'Payment method' ) }</dt>
							<dd>{ view.paymentMethod }</dd>
						</div>
					) }
					{ view.nextPayment && (
						<div className={ `${ styles.row } ${ styles.next }` }>
							<dt>{ view.nextPaymentLabel }</dt>
							<dd>{ view.nextPayment }</dd>
						</div>
					) }
				</dl>
				{ view.creditAdded && (
					<p className={ styles.creditNote }>{ view.creditAdded }</p>
				) }

				<div className={ styles.actions }>
					<Button size="lg" href={ view.dashboardUrl }>
						{ __( 'Open Dashboard' ) }
					</Button>
					<Button
						tone="neutral"
						look="outline"
						size="lg"
						icon={ <DownloadIcon aria-hidden="true" /> }
						href={ view.receiptUrl || undefined }
						disabled={ ! view.receiptUrl }
						target="_blank"
					>
						{ __( 'Download invoice' ) }
					</Button>
				</div>
			</PageCard>
		</div>
	);
};
