import {
	DevicesIcon,
	EyeLucideIcon,
	GlobeLucideIcon,
	LockLucideIcon,
	WifiIcon,
} from 'assets/icons';

const GLYPHS = {
	lock: LockLucideIcon,
	wifi: WifiIcon,
	eye: EyeLucideIcon,
	devices: DevicesIcon,
	globe: GlobeLucideIcon,
};

/**
 * A content item's glyph by the name `content.js` gives it, at the mockup's
 * 20px and 1.3px stroke. Colour comes from the host.
 *
 * @param {Object} props
 * @param {string} props.name `lock` | `wifi` | `eye` | `devices` | `globe`
 */
export const VpnGlyph = ( { name } ) => {
	const Glyph = GLYPHS[ name ];
	return Glyph ? <Glyph size={ 20 } strokeWidth={ 1.56 } /> : null;
};
