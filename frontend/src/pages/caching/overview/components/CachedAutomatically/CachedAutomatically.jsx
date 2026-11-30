import { __ } from 'lib/i18n';
import classNames from 'classnames';

import {
	PanelsTopLeftIcon,
	ImageIcon,
	Settings2Icon,
	UserRoundIcon,
} from 'assets/icons';

import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

const ITEMS = [
	{
		key: 'pages',
		Icon: PanelsTopLeftIcon,
		tone: styles.success,
		title: __( 'Page content' ),
		text: __( 'Pages, posts and archives' ),
	},
	{
		key: 'assets',
		Icon: ImageIcon,
		tone: styles.pink,
		title: __( 'Static assets' ),
		text: __( 'Images, stylesheets, scripts and fonts' ),
	},
	{
		key: 'rules',
		Icon: Settings2Icon,
		tone: styles.caution,
		title: __( 'Smart rules' ),
		text: __( 'Requests with matching query strings, cookies or paths' ),
	},
	{
		key: 'dynamic',
		Icon: UserRoundIcon,
		tone: styles.accent,
		title: __( 'Dynamic pages' ),
		text: __( 'Carts, checkout and sign-in pages' ),
	},
];

export const CachedAutomatically = () => (
	<PageCard
		aria-label={ __( 'What is cached automatically' ) }
		className={ styles.card }
		title={ __( 'What content can be cached?' ) }
		subtitle={ __(
			'Trafficmind applies caching rules to eligible content'
		) }
	>
		<ul className={ styles.grid }>
			{ ITEMS.map( ( { key, Icon, tone, title, text } ) => (
				<li key={ key } className={ styles.item }>
					<span
						className={ classNames( styles.icon, tone ) }
						aria-hidden="true"
					>
						<Icon size={ 20 } />
					</span>
					<span className={ styles.body }>
						<span className={ styles.itemTitle }>{ title }</span>
						<span className={ styles.itemText }>{ text }</span>
					</span>
				</li>
			) ) }
		</ul>
	</PageCard>
);
