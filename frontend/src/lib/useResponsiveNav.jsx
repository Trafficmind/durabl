import { useEffect, useMemo, useRef, useState } from '@wordpress/element';

const CHAR_WIDTH = 7;
const TAB_PADDING = 36;

const defaultGetItemWidth = ( item ) => {
	const label =
		typeof item === 'string' ? item : item.title || item.label || '';
	return label.length * CHAR_WIDTH + TAB_PADDING;
};

const trimToWidth = ( visible, widths, availableWidth, getKey, pinnedKey ) => {
	let sum = widths.reduce( ( a, b ) => a + b, 0 );
	const trimmed = [];
	while ( visible.length > 1 && sum > availableWidth ) {
		const lastIdx = visible.length - 1;
		const isPinnedLast = getKey( visible[ lastIdx ] ) === pinnedKey;
		const removeIdx = isPinnedLast ? lastIdx - 1 : lastIdx;
		sum -= widths[ removeIdx ];
		trimmed.push( visible[ removeIdx ] );
		visible.splice( removeIdx, 1 );
		widths.splice( removeIdx, 1 );
	}
	return trimmed;
};

const computeNavSplit = ( {
	items,
	container,
	getItemWidth,
	getKey,
	reservedWidth,
	fallbackCount,
	maxCount,
	pinnedKey,
} ) => {
	const limit =
		maxCount != null ? Math.min( maxCount, items.length ) : items.length;
	const availableWidth = container
		? Math.max( 0, container.offsetWidth - reservedWidth )
		: null;

	let count = 0;
	let totalWidth = 0;
	for ( let i = 0; i < limit; i++ ) {
		const w = getItemWidth( items[ i ] );
		if (
			availableWidth != null &&
			totalWidth + w > availableWidth &&
			count > 0
		) {
			break;
		}
		totalWidth += w;
		count++;
	}

	if ( availableWidth == null ) {
		count = Math.min( count, fallbackCount );
	}

	let visible = items.slice( 0, count );

	// Ensure pinned item is visible
	if ( pinnedKey != null && visible.length > 0 ) {
		const alreadyVisible = visible.some(
			( item ) => getKey( item ) === pinnedKey
		);
		if ( ! alreadyVisible ) {
			const pinnedItem = items.find(
				( item ) => getKey( item ) === pinnedKey
			);
			if ( pinnedItem ) {
				visible = [ ...visible.slice( 0, -1 ), pinnedItem ];
				if ( availableWidth != null ) {
					trimToWidth(
						visible,
						visible.map( getItemWidth ),
						availableWidth,
						getKey,
						pinnedKey
					);
				}
			}
		}
	}

	const visibleKeys = new Set( visible.map( ( item ) => getKey( item ) ) );
	const remaining = items.filter(
		( item ) => ! visibleKeys.has( getKey( item ) )
	);

	return { visibleItems: visible, remainingItems: remaining };
};

const adjustActive = ( {
	prevVisible,
	prevRemaining,
	newActiveKey,
	itemOrder,
	container,
	getItemWidth,
	getKey,
	reservedWidth,
	maxCount,
} ) => {
	if ( newActiveKey == null || prevVisible.length === 0 ) {
		return { visibleItems: prevVisible, remainingItems: prevRemaining };
	}

	let visible = [ ...prevVisible ];
	let remaining = [ ...prevRemaining ];

	const availableWidth = container
		? Math.max( 0, container.offsetWidth - reservedWidth )
		: null;

	// Step 1: bring active tab into visible if needed
	const isAlreadyVisible = visible.some(
		( item ) => getKey( item ) === newActiveKey
	);
	if ( ! isAlreadyVisible ) {
		const activeItem = remaining.find(
			( item ) => getKey( item ) === newActiveKey
		);
		if ( activeItem ) {
			const dropped = visible[ visible.length - 1 ];
			visible = [ ...visible.slice( 0, -1 ), activeItem ];
			remaining = remaining.filter(
				( item ) => getKey( item ) !== newActiveKey
			);
			if ( dropped ) {
				remaining = [ ...remaining, dropped ];
			}

			// Trim if active item is wider than what was dropped
			if ( availableWidth != null && visible.length > 1 ) {
				const widths = visible.map( getItemWidth );
				const trimmed = trimToWidth(
					visible,
					widths,
					availableWidth,
					getKey,
					newActiveKey
				);
				// Put trimmed items back into remaining in original order
				if ( trimmed.length > 0 ) {
					remaining = [ ...remaining, ...trimmed ];
				}
			}
		}
	}

	// Step 2: fill freed space with remaining items in original items order
	const limit = maxCount ?? Infinity;
	const orderedRemaining = [ ...remaining ].sort(
		( a, b ) =>
			( itemOrder.get( getKey( a ) ) ?? 0 ) -
			( itemOrder.get( getKey( b ) ) ?? 0 )
	);

	let totalWidth =
		availableWidth != null
			? visible.reduce( ( sum, item ) => sum + getItemWidth( item ), 0 )
			: 0;

	const toAdd = [];
	for ( const item of orderedRemaining ) {
		if ( visible.length + toAdd.length >= limit ) {
			break;
		}
		if ( availableWidth != null ) {
			const w = getItemWidth( item );
			if ( totalWidth + w > availableWidth ) {
				break;
			}
			totalWidth += w;
		}
		toAdd.push( item );
	}

	if ( toAdd.length > 0 ) {
		const addedKeys = new Set( toAdd.map( ( item ) => getKey( item ) ) );
		visible = [ ...visible, ...toAdd ];
		remaining = remaining.filter(
			( item ) => ! addedKeys.has( getKey( item ) )
		);
		visible.sort(
			( a, b ) =>
				( itemOrder.get( getKey( a ) ) ?? 0 ) -
				( itemOrder.get( getKey( b ) ) ?? 0 )
		);
	}

	return { visibleItems: visible, remainingItems: remaining };
};

const useResponsiveNav = ( {
	items,
	containerRef,
	getItemWidth = defaultGetItemWidth,
	reservedWidth = 0,
	fallbackCount = 6,
	maxCount = null,
	getKey = ( item ) => ( typeof item === 'string' ? item : item.type ),
	activeKey = null,
} ) => {
	const [ navState, setNavState ] = useState( {
		visibleItems: [],
		remainingItems: [],
	} );

	const getItemWidthRef = useRef( getItemWidth );
	const getKeyRef = useRef( getKey );
	const activeKeyRef = useRef( activeKey );
	const itemsRef = useRef( items );
	const isFirstActiveEffectRef = useRef( true );

	// Keep refs in sync on every render without triggering effects
	getItemWidthRef.current = getItemWidth;
	getKeyRef.current = getKey;
	activeKeyRef.current = activeKey;
	itemsRef.current = items;

	// Stable item order map, recomputed only when items change
	const itemOrder = useMemo(
		() => new Map( items.map( ( item, i ) => [ getKey( item ), i ] ) ),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ items ]
	);

	// Full recalculation: resize or config change
	useEffect( () => {
		isFirstActiveEffectRef.current = true;

		const recalculate = () => {
			const result = computeNavSplit( {
				items,
				container: containerRef.current,
				getItemWidth: getItemWidthRef.current,
				getKey: getKeyRef.current,
				reservedWidth,
				fallbackCount,
				maxCount,
				pinnedKey: activeKeyRef.current,
			} );
			setNavState( result );
		};

		recalculate();

		const container = containerRef.current;
		if ( ! container ) {
			return;
		}

		const observer = new ResizeObserver( recalculate );
		observer.observe( container );

		return () => observer.disconnect();
	}, [ items, containerRef, reservedWidth, fallbackCount, maxCount ] );

	// Stable adjustment: only when active tab changes
	useEffect( () => {
		// Skip on mount — recalculate() already pins activeKey via pinnedKey
		if ( isFirstActiveEffectRef.current ) {
			isFirstActiveEffectRef.current = false;
			return;
		}
		if ( activeKey == null ) {
			return;
		}

		setNavState( ( prev ) =>
			adjustActive( {
				prevVisible: prev.visibleItems,
				prevRemaining: prev.remainingItems,
				newActiveKey: activeKey,
				itemOrder,
				container: containerRef.current,
				getItemWidth: getItemWidthRef.current,
				getKey: getKeyRef.current,
				reservedWidth,
				maxCount,
			} )
		);
	}, [ activeKey, itemOrder, containerRef, reservedWidth, maxCount ] );

	return {
		visibleItems: navState.visibleItems,
		remainingItems: navState.remainingItems,
	};
};

export default useResponsiveNav;
