/**
 * RelyWP Store Credit - voucher gift-card renderer.
 *
 * Shared between the admin live preview and the My Account voucher list.
 * Builds the gift card as an SVG so it can be displayed crisply and exported
 * to a PNG the customer can save or download.
 *
 * Also draws the dynamic product images of store credit / gift card products
 * (no voucher code, amount follows the customer's choice).
 *
 * Exposes:
 *   window.sscpBuildVoucherCardSVG( options ) -> SVG string
 *   window.sscpVoucherCardDownload( options, filename ) -> downloads a PNG
 *   window.sscpFormatCardAmount( number, currency ) -> formatted price string
 */
( function () {
	'use strict';

	var CARD_W = 480;
	var CARD_H = 300;
	var PAD = 28;

	/**
	 * Escape a string for safe inclusion in XML/SVG text.
	 *
	 * @param {string} str Raw text.
	 * @return {string} Escaped text.
	 */
	function esc( str ) {
		return String( str == null ? '' : str )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&apos;' );
	}

	/**
	 * Resolve a named position to coordinates + text anchor.
	 *
	 * @param {string} pos  One of top-left, top-right, center, bottom-left, bottom-right.
	 * @param {number} band Vertical offset from the edge for stacked items.
	 * @return {Object} { x, y, anchor }
	 */
	function resolvePos( pos, band ) {
		band = band || 0;
		var map = {
			'top-left': { x: PAD, y: PAD + 46 + band, anchor: 'start' },
			'top-right': { x: CARD_W - PAD, y: PAD + 46 + band, anchor: 'end' },
			'center': { x: CARD_W / 2, y: CARD_H / 2 + band, anchor: 'middle' },
			'bottom-left': { x: PAD, y: CARD_H - PAD - band, anchor: 'start' },
			'bottom-right': { x: CARD_W - PAD, y: CARD_H - PAD - band, anchor: 'end' }
		};
		return map[ pos ] || map['bottom-right'];
	}

	/**
	 * Resolve a position for a pill element (e.g. the code badge).
	 *
	 * Unlike resolvePos (which returns a text baseline), this returns the pill's
	 * vertical CENTRE, kept a consistent PAD away from the card edges so the
	 * pill never sits too close to the bottom/top.
	 *
	 * @param {string} pos    Named position.
	 * @param {number} pillH  Pill height.
	 * @param {number} band   Extra vertical offset for stacking.
	 * @return {Object} { x, y, anchor }
	 */
	function resolvePillPos( pos, pillH, band ) {
		band = band || 0;
		var half = pillH / 2;
		var topY = PAD + half + band;
		var botY = CARD_H - PAD - half - band;
		var map = {
			'top-left': { x: PAD, y: topY, anchor: 'start' },
			'top-right': { x: CARD_W - PAD, y: topY, anchor: 'end' },
			'center': { x: CARD_W / 2, y: CARD_H / 2 + band, anchor: 'middle' },
			'bottom-left': { x: PAD, y: botY, anchor: 'start' },
			'bottom-right': { x: CARD_W - PAD, y: botY, anchor: 'end' }
		};
		return map[ pos ] || map['bottom-right'];
	}

	/**
	 * Convert a "percentage of the card height" value into a pixel font size.
	 *
	 * @param {*}      raw Raw value (percentage).
	 * @param {number} def Default percentage when the value is invalid.
	 * @param {number} min Minimum allowed percentage.
	 * @param {number} max Maximum allowed percentage.
	 * @return {number} Font size in SVG user units (px).
	 */
	function pctToPx( raw, def, min, max ) {
		var p = parseFloat( raw );
		if ( ! ( p > 0 ) ) {
			p = def;
		}
		if ( p < min ) {
			p = min;
		}
		if ( p > max ) {
			p = max;
		}
		return ( p / 100 ) * CARD_H;
	}

	/**
	 * Build the <defs> markup (gradient + selected pattern).
	 *
	 * @param {Object} o Normalised options.
	 * @return {string} SVG defs markup.
	 */
	function buildDefs( o ) {
		var defs = '';
		var gradId = 'sscpCardGrad' + o.uid;
		var patId = 'sscpCardPat' + o.uid;

		defs += '<linearGradient id="' + gradId + '" x1="0%" y1="0%" x2="100%" y2="100%">' +
			'<stop offset="0%" stop-color="' + esc( o.bgColor ) + '"/>' +
			'<stop offset="100%" stop-color="' + esc( o.bgColor2 ) + '"/>' +
			'</linearGradient>';

		var p = o.accentColor;
		if ( o.bgType === 'pattern' ) {
			if ( o.pattern === 'dots' ) {
				defs += '<pattern id="' + patId + '" width="22" height="22" patternUnits="userSpaceOnUse">' +
					'<circle cx="4" cy="4" r="2.4" fill="' + esc( p ) + '" opacity="0.30"/></pattern>';
			} else if ( o.pattern === 'grid' ) {
				defs += '<pattern id="' + patId + '" width="26" height="26" patternUnits="userSpaceOnUse">' +
					'<path d="M26 0H0V26" fill="none" stroke="' + esc( p ) + '" stroke-width="1" opacity="0.25"/></pattern>';
			} else if ( o.pattern === 'lines' ) {
				defs += '<pattern id="' + patId + '" width="18" height="18" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">' +
					'<rect width="6" height="18" fill="' + esc( p ) + '" opacity="0.18"/></pattern>';
			} else if ( o.pattern === 'chevron' ) {
				defs += '<pattern id="' + patId + '" width="32" height="18" patternUnits="userSpaceOnUse">' +
					'<path d="M0 18L16 2L32 18" fill="none" stroke="' + esc( p ) + '" stroke-width="2.5" opacity="0.22"/></pattern>';
			} else if ( o.pattern === 'confetti' ) {
				defs += '<pattern id="' + patId + '" width="48" height="48" patternUnits="userSpaceOnUse">' +
					'<rect x="6" y="8" width="7" height="7" rx="1.5" fill="' + esc( p ) + '" opacity="0.30" transform="rotate(20 9 11)"/>' +
					'<rect x="32" y="26" width="6" height="6" rx="1.5" fill="' + esc( p ) + '" opacity="0.26" transform="rotate(-15 35 29)"/>' +
					'<circle cx="38" cy="9" r="3" fill="' + esc( p ) + '" opacity="0.24"/>' +
					'<circle cx="12" cy="36" r="2.5" fill="' + esc( p ) + '" opacity="0.22"/></pattern>';
			}
		}

		return '<defs>' + defs + '</defs>';
	}

	/**
	 * Build the background layer.
	 *
	 * @param {Object} o Normalised options.
	 * @return {string} SVG markup.
	 */
	function buildBackground( o ) {
		var bg = '';
		var fill;

		if ( o.bgType === 'solid' ) {
			fill = esc( o.bgColor );
		} else {
			fill = 'url(#sscpCardGrad' + o.uid + ')';
		}

		if ( o.bgType === 'image' && o.bgImage ) {
			bg += '<rect x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" fill="' + esc( o.bgColor ) + '"/>';
			bg += '<image href="' + esc( o.bgImage ) + '" xlink:href="' + esc( o.bgImage ) + '" x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" preserveAspectRatio="xMidYMid slice"/>';
			bg += '<rect x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" fill="rgba(0,0,0,0.28)"/>';
		} else {
			bg += '<rect x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" fill="' + fill + '"/>';
			if ( o.bgType === 'pattern' ) {
				bg += '<rect x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" fill="url(#sscpCardPat' + o.uid + ')"/>';
			}
		}

		return bg;
	}

	/**
	 * Build template-specific decorations.
	 *
	 * @param {Object} o Normalised options.
	 * @return {string} SVG markup.
	 */
	function buildDecor( o ) {
		var d = '';
		var a = esc( o.accentColor );

		switch ( o.template ) {
			case 'modern':
				d += '<circle cx="' + ( CARD_W - 40 ) + '" cy="-20" r="120" fill="' + a + '" opacity="0.12"/>';
				d += '<circle cx="' + ( CARD_W - 70 ) + '" cy="40" r="60" fill="' + a + '" opacity="0.10"/>';
				break;
			case 'minimal':
				d += '<line x1="' + PAD + '" y1="' + ( PAD + 56 ) + '" x2="' + ( PAD + 60 ) + '" y2="' + ( PAD + 56 ) + '" stroke="' + a + '" stroke-width="3" stroke-linecap="round"/>';
				break;
			case 'festive':
				d += '<g opacity="0.9">';
				d += '<circle cx="60" cy="40" r="4" fill="' + a + '"/>';
				d += '<rect x="120" y="26" width="8" height="8" rx="2" fill="' + a + '" transform="rotate(20 124 30)"/>';
				d += '<circle cx="' + ( CARD_W - 70 ) + '" cy="50" r="3.5" fill="' + a + '"/>';
				d += '<rect x="' + ( CARD_W - 120 ) + '" y="30" width="7" height="7" rx="2" fill="' + a + '" transform="rotate(-15 ' + ( CARD_W - 116 ) + ' 34)"/>';
				d += '</g>';
				break;
			case 'ticket':
				d += '<circle cx="0" cy="' + ( CARD_H / 2 ) + '" r="18" fill="#ffffff"/>';
				d += '<circle cx="' + CARD_W + '" cy="' + ( CARD_H / 2 ) + '" r="18" fill="#ffffff"/>';
				d += '<line x1="' + ( CARD_W * 0.66 ) + '" y1="20" x2="' + ( CARD_W * 0.66 ) + '" y2="' + ( CARD_H - 20 ) + '" stroke="' + a + '" stroke-width="2" stroke-dasharray="4 6" opacity="0.6"/>';
				break;
			case 'classic':
			default:
				d += '<rect x="10" y="10" width="' + ( CARD_W - 20 ) + '" height="' + ( CARD_H - 20 ) + '" rx="12" fill="none" stroke="' + a + '" stroke-width="1.5" opacity="0.55"/>';
				break;
		}

		return d;
	}

	/**
	 * Build a positioned text label, optionally with a rounded backing pill.
	 *
	 * @param {Object} cfg Text config.
	 * @return {string} SVG markup.
	 */
	function buildLabel( cfg ) {
		var x = cfg.x;
		var anchor = cfg.anchor;
		var out = '';

		if ( cfg.pill ) {
			// Estimate text width including letter-spacing, then pad generously.
			var spacing = cfg.spacing ? parseFloat( cfg.spacing ) : 0;
			var charW = cfg.size * 0.64;
			var textW = cfg.text.length * charW + ( cfg.text.length - 1 ) * spacing;
			var padX = 18;
			var w = Math.max( 40, textW + padX * 2 );
			var h = cfg.size + 18;
			var rx = x;
			if ( anchor === 'end' ) {
				rx = x - w;
			} else if ( anchor === 'middle' ) {
				rx = x - w / 2;
			}
			// Treat cfg.y as the vertical centre of the pill so the text sits
			// dead-centre inside it.
			var top = cfg.y - h / 2;
			out += '<rect x="' + rx + '" y="' + top + '" width="' + w + '" height="' + h + '" rx="' + ( h / 2 ) + '" fill="rgba(0,0,0,0.28)"/>';

			// The text is always centred inside the pill regardless of which
			// corner the pill sits in. Letter-spacing adds trailing space after
			// the final glyph, so nudge left by half of it to keep it optically
			// centred.
			var tx = rx + w / 2 - spacing / 2;
			out += '<text x="' + tx + '" y="' + cfg.y + '" text-anchor="middle" dominant-baseline="central" ' +
				'font-family="' + esc( cfg.font || "Arial, Helvetica, sans-serif" ) + '" ' +
				'font-size="' + cfg.size + '" font-weight="' + ( cfg.weight || 600 ) + '" ' +
				( cfg.spacing ? 'letter-spacing="' + cfg.spacing + '" ' : '' ) +
				'fill="' + esc( cfg.color ) + '"' + ( cfg.opacity ? ' opacity="' + cfg.opacity + '"' : '' ) + '>' +
				esc( cfg.text ) + '</text>';

			return out;
		}

		out += '<text x="' + x + '" y="' + cfg.y + '" text-anchor="' + anchor + '" ' +
			( cfg.baseline ? 'dominant-baseline="' + esc( cfg.baseline ) + '" ' : '' ) +
			'font-family="' + esc( cfg.font || "Arial, Helvetica, sans-serif" ) + '" ' +
			'font-size="' + cfg.size + '" font-weight="' + ( cfg.weight || 600 ) + '" ' +
			( cfg.spacing ? 'letter-spacing="' + cfg.spacing + '" ' : '' ) +
			'fill="' + esc( cfg.color ) + '"' + ( cfg.opacity ? ' opacity="' + cfg.opacity + '"' : '' ) + '>' +
			esc( cfg.text ) + '</text>';

		return out;
	}

	/**
	 * Build the optional logo badge.
	 *
	 * @param {Object} o Normalised options.
	 * @return {string} SVG markup.
	 */
	function buildLogo( o ) {
		if ( ! o.logo ) {
			return '';
		}

		var w = 96;
		var h = 64;
		var x;
		var y;

		switch ( o.logoPos ) {
			case 'top-left':
				x = PAD;
				y = PAD;
				break;
			case 'bottom-left':
				x = PAD;
				y = CARD_H - PAD - h;
				break;
			case 'bottom-right':
				x = CARD_W - PAD - w;
				y = CARD_H - PAD - h;
				break;
			case 'center':
				x = ( CARD_W - w ) / 2;
				y = ( CARD_H - h ) / 2;
				break;
			case 'top-right':
			default:
				x = CARD_W - PAD - w;
				y = PAD;
				break;
		}

		return '<image href="' + esc( o.logo ) + '" xlink:href="' + esc( o.logo ) + '" ' +
			'x="' + x + '" y="' + y + '" width="' + w + '" height="' + h + '" ' +
			'preserveAspectRatio="xMidYMid meet"/>';
	}

	/**
	 * Normalise raw options with defaults.
	 *
	 * @param {Object} raw Raw options.
	 * @return {Object} Normalised options.
	 */
	function normalise( raw ) {
		raw = raw || {};
		return {
			// Suffix for the SVG ids (gradient, pattern, clip) so several cards
			// with different designs can share a page without resolving to the
			// first card's defs.
			uid: raw.uid ? '-' + String( raw.uid ).replace( /[^a-zA-Z0-9_-]/g, '' ) : '',
			showCode: raw.showCode !== false && raw.showCode !== 0 && raw.showCode !== '0',
			template: raw.template || 'classic',
			title: raw.title != null ? raw.title : 'Gift Voucher',
			showTitle: raw.showTitle !== false && raw.showTitle !== 0 && raw.showTitle !== '0',
			showStore: raw.showStore !== false && raw.showStore !== 0 && raw.showStore !== '0',
			storeName: raw.storeName || '',
			bgType: raw.bgType || 'gradient',
			bgColor: raw.bgColor || '#b8860b',
			bgColor2: raw.bgColor2 || '#8a6209',
			pattern: raw.pattern || 'dots',
			bgImage: raw.bgImage || '',
			logo: raw.logo || '',
			logoPos: raw.logoPos || 'top-right',
			textColor: raw.textColor || '#ffffff',
			accentColor: raw.accentColor || '#ffe9a8',
			amount: raw.amount != null ? raw.amount : '$25.00',
			code: raw.code || 'CREDIT-XXXXXXXX',
			amountPos: raw.amountPos || 'bottom-right',
			codePos: raw.codePos || 'center',
			// Sizes are stored as a percentage of the card height and converted
			// to pixels here.
			amountSize: pctToPx( raw.amountSize, 14, 4, 30 ),
			codeSize: pctToPx( raw.codeSize, 7, 3, 16 )
		};
	}

	/**
	 * Build the full gift-card SVG string.
	 *
	 * @param {Object} raw Raw options.
	 * @return {string} SVG markup.
	 */
	function buildVoucherCardSVG( raw ) {
		var o = normalise( raw );
		var titleFont = ( o.template === 'classic' || o.template === 'festive' ) ? 'Georgia, \'Times New Roman\', serif' : 'Arial, Helvetica, sans-serif';

		var svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" ' +
			'viewBox="0 0 ' + CARD_W + ' ' + CARD_H + '" width="' + CARD_W + '" height="' + CARD_H + '" ' +
			'role="img" preserveAspectRatio="xMidYMid meet">';

		svg += buildDefs( o );

		// Everything is clipped to a rounded rect for the card shape.
		svg += '<clipPath id="sscpCardClip' + o.uid + '"><rect x="0" y="0" width="' + CARD_W + '" height="' + CARD_H + '" rx="18"/></clipPath>';
		svg += '<g clip-path="url(#sscpCardClip' + o.uid + ')">';
		svg += buildBackground( o );
		svg += buildDecor( o );

		// Title + store name across the top.
		if ( o.showTitle && o.title ) {
			svg += buildLabel( {
				text: o.title, x: PAD, y: PAD + 24, anchor: 'start',
				size: 22, weight: 700, color: o.textColor, font: titleFont
			} );
		}
		if ( o.showStore && o.storeName ) {
			svg += buildLabel( {
				text: o.storeName, x: CARD_W - PAD, y: PAD + 18, anchor: 'end',
				size: 13, weight: 600, color: o.textColor, opacity: 0.85
			} );
		}

		// Amount (hero). Product cards may have no amount to show yet.
		//
		// resolvePos() gives a text baseline, which for the centre slot would put
		// the glyphs above the middle of the card; centre the text on its own
		// middle instead. When the code pill shares the centre slot, centre the
		// amount + pill as one block.
		var ap = resolvePos( o.amountPos );
		var codePillH = o.codeSize + 18;
		var stackGap = 14;
		var centred = o.amountPos === 'center';
		var stackedCentre = centred && o.showCode && o.codePos === o.amountPos;
		var amountY = ap.y;
		if ( stackedCentre ) {
			amountY = CARD_H / 2 - ( stackGap + codePillH ) / 2;
		}
		if ( String( o.amount ) !== '' ) {
			svg += buildLabel( {
				text: o.amount, x: ap.x, y: amountY, anchor: ap.anchor,
				baseline: centred ? 'central' : '',
				size: o.amountSize, weight: 800, color: o.accentColor
			} );
		}

		// Code (monospace pill). Product cards have no code.
		if ( o.showCode ) {
			var cp;
			if ( stackedCentre ) {
				cp = { x: CARD_W / 2, y: CARD_H / 2 + ( o.amountSize + stackGap ) / 2, anchor: 'middle' };
			} else {
				cp = resolvePillPos( o.codePos, codePillH, o.codePos === o.amountPos ? o.amountSize + 18 : 0 );
			}
			svg += buildLabel( {
				text: o.code, x: cp.x, y: cp.y, anchor: cp.anchor,
				size: o.codeSize, weight: 700, color: o.textColor, spacing: '1.5',
				font: "'Courier New', monospace", pill: true
			} );
		}

		// Logo badge.
		svg += buildLogo( o );

		svg += '</g>';
		svg += '</svg>';

		return svg;
	}

	/**
	 * Convert an SVG string to a PNG Blob via canvas.
	 *
	 * @param {string} svg   SVG markup.
	 * @param {number} scale Resolution multiplier.
	 * @return {Promise<Blob>} Resolves with a PNG blob.
	 */
	function svgToPngBlob( svg, scale ) {
		scale = scale || 2;
		return new Promise( function ( resolve, reject ) {
			var img = new Image();
			img.onload = function () {
				try {
					var canvas = document.createElement( 'canvas' );
					canvas.width = CARD_W * scale;
					canvas.height = CARD_H * scale;
					var ctx = canvas.getContext( '2d' );
					ctx.drawImage( img, 0, 0, canvas.width, canvas.height );
					canvas.toBlob( function ( blob ) {
						blob ? resolve( blob ) : reject( new Error( 'toBlob failed' ) );
					}, 'image/png' );
				} catch ( e ) {
					reject( e );
				}
			};
			img.onerror = reject;
			img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent( svg );
		} );
	}

	/**
	 * Trigger a browser download of a blob.
	 *
	 * @param {Blob}   blob     File blob.
	 * @param {string} filename Download filename.
	 */
	function triggerDownload( blob, filename ) {
		var url = URL.createObjectURL( blob );
		var a = document.createElement( 'a' );
		a.href = url;
		a.download = filename;
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		setTimeout( function () {
			URL.revokeObjectURL( url );
		}, 1000 );
	}

	/**
	 * Build the card and download it as a PNG (falls back to SVG).
	 *
	 * @param {Object} options  Card options.
	 * @param {string} filename Base filename (without extension).
	 */
	function downloadVoucherCard( options, filename ) {
		var svg = buildVoucherCardSVG( options );
		filename = filename || 'voucher';
		svgToPngBlob( svg, 2 ).then( function ( blob ) {
			triggerDownload( blob, filename + '.png' );
		} ).catch( function () {
			// Custom/cross-origin images can taint the canvas; fall back to SVG.
			var blob = new Blob( [ svg ], { type: 'image/svg+xml' } );
			triggerDownload( blob, filename + '.svg' );
		} );
	}

	/**
	 * Format a number the way WooCommerce prints prices, for the amount on a
	 * card that follows what the customer types.
	 *
	 * @param {number} num      Amount.
	 * @param {Object} currency { symbol, position, decimals, decimalSep, thousandSep }.
	 * @return {string} Formatted amount.
	 */
	function formatCardAmount( num, currency ) {
		currency = currency || {};
		var decimals = parseInt( currency.decimals, 10 );
		if ( isNaN( decimals ) || decimals < 0 ) {
			decimals = 2;
		}

		var n = Math.abs( parseFloat( num ) || 0 );
		var parts = n.toFixed( decimals ).split( '.' );
		var whole = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, currency.thousandSep != null ? currency.thousandSep : ',' );
		var number = whole + ( parts[ 1 ] ? ( currency.decimalSep || '.' ) + parts[ 1 ] : '' );
		var symbol = currency.symbol || '';

		switch ( currency.position ) {
			case 'right':
				return number + symbol;
			case 'left_space':
				return symbol + ' ' + number;
			case 'right_space':
				return number + ' ' + symbol;
			case 'left':
			default:
				return symbol + number;
		}
	}

	window.sscpBuildVoucherCardSVG = buildVoucherCardSVG;
	window.sscpVoucherCardDownload = downloadVoucherCard;
	window.sscpFormatCardAmount = formatCardAmount;
} )();
