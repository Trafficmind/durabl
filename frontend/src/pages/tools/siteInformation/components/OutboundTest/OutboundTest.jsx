import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { CheckLucideIcon, XIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Select } from 'components/Select';
import { boardStroke } from '../../../lib/iconStroke';
import { useOutboundTest } from './hooks/useOutboundTest';
import styles from './styles.module.css';

/**
 * The Connectivity card's outbound request test: one of the server's
 * addresses, the transport, Send, and the answer under them.
 *
 * @param {Object}                            props
 * @param {Array<{key: string, url: string}>} props.targets the addresses the server offers
 */
export const OutboundTest = ( { targets } ) => {
	const {
		targets: options,
		target,
		setTarget,
		transports,
		transport,
		setTransport,
		testing,
		handleTest,
		result,
	} = useOutboundTest( targets );
	const Mark = result?.ok ? CheckLucideIcon : XIcon;

	return (
		<div className={ styles.test }>
			<p className={ styles.title } id="tm-outbound-test">
				{ __( 'Outbound request test' ) }
			</p>
			<div
				className={ styles.form }
				role="group"
				aria-labelledby="tm-outbound-test"
			>
				<div className={ styles.controls }>
					<div className={ styles.target }>
						<Select
							size="lg"
							options={ options }
							value={ target }
							onChange={ setTarget }
							disabled={ 0 === options.length }
							ariaLabel={ __( 'URL' ) }
						/>
					</div>
					<div className={ styles.transport }>
						<Select
							size="lg"
							fit
							options={ transports }
							value={ transport }
							onChange={ setTransport }
							ariaLabel={ __( 'Connection method' ) }
						/>
					</div>
					<Button
						size="lg"
						loading={ testing }
						disabled={ ! target }
						onClick={ handleTest }
					>
						{ __( 'Send' ) }
					</Button>
				</div>
				{ /* The status region is always there and only its content
				   changes, so a screen reader announces the first result too. */ }
				<div role="status">
					{ result && (
						<>
							<p className={ styles.result }>
								<span
									className={ classNames(
										styles.mark,
										! result.ok && styles.markFailed
									) }
								>
									<Mark
										size={ 16 }
										strokeWidth={ boardStroke( 16 ) }
										aria-hidden="true"
									/>
								</span>
								<span className={ styles.resultTitle }>
									{ result.title }
								</span>
								<span className={ styles.facts }>
									{ result.facts }
								</span>
							</p>
							{ result.tested && (
								<p className={ styles.tested }>
									{ result.tested }
								</p>
							) }
						</>
					) }
				</div>
			</div>
		</div>
	);
};
