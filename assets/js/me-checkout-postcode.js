( function () {
	'use strict';

	// Injetado pelo CheckoutPostcodeAutofillController: { restUrl, nonce, nonceHeader, restNonce }.
	var config = window.meCheckoutPostcode;

	if ( ! config || ! config.restUrl || ! config.nonce || ! config.nonceHeader || typeof window.fetch !== 'function' ) {
		return;
	}

	var TIMEOUT_MS         = 8000;
	var CART_STORE         = 'wc/store/cart';
	var CHECKOUT_STORE     = 'wc/store/checkout';
	var NEIGHBORHOOD_KEY   = 'melhor-envio-cotacao/neighborhood';
	var ADDRESS_FIELDS     = [ 'street', 'neighborhood', 'city', 'state' ];
	// A UF fica de fora: o WooCommerce costuma pré-preenchê-la pela localização padrão do cliente.
	var LOAD_EMPTY_FIELDS  = [ 'street', 'neighborhood', 'city' ];
	var CLASSIC_FIELD_IDS  = { street: 'address_1', neighborhood: 'neighborhood', city: 'city', state: 'state' };
	var BLOCKS_ADDRESS_KEY = { street: 'address_1', neighborhood: NEIGHBORHOOD_KEY, city: 'city', state: 'state' };

	// Ids do campo de CEP: clássico usa "_" (billing_postcode), o Blocks usa "-" (billing-postcode).
	var POSTCODE_INPUTS = {
		billing_postcode: { id: 'billing_postcode', mode: 'classic', type: 'billing' },
		shipping_postcode: { id: 'shipping_postcode', mode: 'classic', type: 'shipping' },
		'billing-postcode': { id: 'billing-postcode', mode: 'blocks', type: 'billing' },
		'shipping-postcode': { id: 'shipping-postcode', mode: 'blocks', type: 'shipping' },
	};

	// Estado por formulário: último CEP consultado e valores que o próprio script preencheu.
	var forms = {};

	// Formulários já avaliados na carga da página (uma vez cada).
	var loadEvaluated = {};

	function normalize( value ) {
		return String( value || '' ).replace( /\D/g, '' );
	}

	function formState( key, initialPostcode ) {
		if ( ! forms[ key ] ) {
			forms[ key ] = { last: normalize( initialPostcode ), pending: null, filled: {} };
		}

		return forms[ key ];
	}

	/**
	 * Põe o CEP no fim da rota, antes da query string que plugins acrescentam ao rest_url
	 * (ex.: ?lang= do WPML). Com permalink simples a rota fica em ?rest_route=, e o CEP vai no
	 * fim desse parâmetro.
	 */
	function postcodeUrl( cep ) {
		var url   = String( config.restUrl );
		var index = url.indexOf( '?' );

		if ( index === -1 ) {
			return url + cep;
		}

		var path  = url.slice( 0, index );
		var query = url.slice( index + 1 );

		if ( /(^|&)rest_route=/.test( query ) ) {
			return path + '?' + query.replace( /((?:^|&)rest_route=[^&#]*)/, '$1' + cep );
		}

		return path + cep + '?' + query;
	}

	// Resolve com o endereço ou null; nunca rejeita, para o checkout seguir manual em qualquer falha.
	function lookup( cep ) {
		var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
		var headers    = { Accept: 'application/json' };
		var timer;

		headers[ config.nonceHeader ] = config.nonce;

		if ( config.restNonce ) {
			headers[ 'X-WP-Nonce' ] = config.restNonce;
		}

		var request = window.fetch( postcodeUrl( cep ), {
			method: 'GET',
			credentials: 'same-origin',
			headers: headers,
			signal: controller ? controller.signal : undefined,
		} ).then( function ( response ) {
			return response.ok ? response.json() : null;
		} );

		var timeout = new Promise( function ( resolve ) {
			timer = setTimeout( function () {
				if ( controller ) {
					controller.abort();
				}
				resolve( null );
			}, TIMEOUT_MS );
		} );

		return Promise.race( [ request, timeout ] )
			.then( function ( address ) {
				return address && address.postcode === cep ? address : null;
			} )
			.catch( function () {
				return null;
			} )
			.then( function ( address ) {
				clearTimeout( timer );
				return address;
			} );
	}

	/**
	 * Valor a gravar num campo, ou null para não mexer nele. Valor vazio da fonte (CEP geral) só
	 * limpa o que o script preencheu e o comprador não editou.
	 */
	function nextValue( current, incoming, previouslyFilled ) {
		current = current || '';

		if ( incoming ) {
			return incoming === current ? null : incoming;
		}

		return current !== '' && previouslyFilled === current ? '' : null;
	}

	function allowedState( uf, states ) {
		return !! ( uf && states && Object.prototype.hasOwnProperty.call( states, uf ) );
	}

	/*
	 * Checkout clássico (jQuery)
	 */

	function classicCountry( type ) {
		var field = document.getElementById( type + '_country' );
		return field ? field.value : '';
	}

	function classicStateOptions( $field ) {
		if ( ! $field.is( 'select' ) ) {
			return null;
		}

		var states = {};
		$field.find( 'option' ).each( function () {
			if ( this.value ) {
				states[ this.value ] = true;
			}
		} );

		return states;
	}

	function classicCanLookup( type ) {
		if ( classicCountry( type ) !== 'BR' ) {
			return false;
		}

		return type !== 'shipping' || window.jQuery( '#ship-to-different-address-checkbox' ).is( ':checked' );
	}

	function fillClassic( type, address, state ) {
		var $ = window.jQuery;

		ADDRESS_FIELDS.forEach( function ( field ) {
			var $field = $( '#' + type + '_' + CLASSIC_FIELD_IDS[ field ] );

			if ( ! $field.length ) {
				return;
			}

			var incoming = address[ field ] || '';

			if ( field === 'state' ) {
				var options = classicStateOptions( $field );
				if ( options && ! allowedState( incoming, options ) ) {
					incoming = '';
				}
			}

			var value = nextValue( $field.val(), incoming, state.filled[ field ] );

			if ( value === null ) {
				return;
			}

			$field.val( value ).trigger( 'change' );
			state.filled[ field ] = value;
		} );
	}

	/*
	 * Checkout Blocks (store wc/store/cart, sem tocar no DOM dos campos)
	 */

	function blocksData() {
		var data = window.wp && window.wp.data;
		return data && data.select( CART_STORE ) ? data : null;
	}

	function blocksAddress( data, type ) {
		var customer = data.select( CART_STORE ).getCustomerData();
		return ( customer && customer[ type + 'Address' ] ) || {};
	}

	function blocksStates() {
		var settings    = window.wc && window.wc.wcSettings;
		var countryData = settings && typeof settings.getSetting === 'function' ? settings.getSetting( 'countryData', {} ) : {};

		return ( countryData && countryData.BR && countryData.BR.states ) || null;
	}

	function blocksCanLookup( type ) {
		var data = blocksData();
		return !! data && blocksAddress( data, type ).country === 'BR';
	}

	function fillBlocks( type, address, state ) {
		var data = blocksData();

		if ( ! data ) {
			return;
		}

		var current = blocksAddress( data, type );
		var states  = blocksStates();
		var patch   = {};
		var changed = false;

		ADDRESS_FIELDS.forEach( function ( field ) {
			var key = BLOCKS_ADDRESS_KEY[ field ];

			// Sem os campos adicionais (WooCommerce < 8.9) o bairro do ME não existe no endereço.
			if ( ! Object.prototype.hasOwnProperty.call( current, key ) ) {
				return;
			}

			var incoming = address[ field ] || '';

			if ( field === 'state' && states && ! allowedState( incoming, states ) ) {
				incoming = '';
			}

			var value = nextValue( current[ key ], incoming, state.filled[ field ] );

			if ( value === null ) {
				return;
			}

			patch[ key ]          = value;
			state.filled[ field ] = value;
			changed               = true;
		} );

		if ( ! changed ) {
			return;
		}

		var cart = data.dispatch( CART_STORE );

		if ( type === 'billing' ) {
			cart.setBillingAddress( patch );
			return;
		}

		cart.setShippingAddress( patch );

		// O bloco de entrega só espelha na cobrança o que passa pelo próprio formulário.
		var checkout = data.select( CHECKOUT_STORE );
		if ( checkout && typeof checkout.getUseShippingAsBilling === 'function' && checkout.getUseShippingAsBilling() ) {
			cart.setBillingAddress( patch );
		}
	}

	/*
	 * Disparo
	 */

	function formKey( target ) {
		return target.mode + ':' + target.type;
	}

	function currentPostcode( target ) {
		var field = document.getElementById( target.id );

		if ( field ) {
			return normalize( field.value );
		}

		var data = target.mode === 'blocks' ? blocksData() : null;
		return data ? normalize( blocksAddress( data, target.type ).postcode ) : '';
	}

	function loadFieldValues( target ) {
		var values = {};
		var $      = window.jQuery;
		var data   = target.mode === 'blocks' ? blocksData() : null;
		var stored = data ? blocksAddress( data, target.type ) : {};

		LOAD_EMPTY_FIELDS.forEach( function ( name ) {
			values[ name ] = target.mode === 'classic'
				? ( $ ? $( '#' + target.type + '_' + CLASSIC_FIELD_IDS[ name ] ).val() : '' ) || ''
				: stored[ BLOCKS_ADDRESS_KEY[ name ] ] || '';
		} );

		return values;
	}

	// Logradouro, bairro ou cidade com valor que não veio deste script (endereço salvo ou digitado).
	function hasForeignAddress( target, state ) {
		var values = loadFieldValues( target );

		return LOAD_EMPTY_FIELDS.some( function ( name ) {
			return values[ name ] !== '' && values[ name ] !== state.filled[ name ];
		} );
	}

	/**
	 * fromLoad: consulta disparada pela carga da página; na resposta o endereço é reconferido, porque
	 * ele pode ter sido digitado ou trazido pelo servidor enquanto a consulta estava no ar.
	 */
	function startLookup( target, state, cep, fromLoad ) {
		var input = document.getElementById( target.id );

		state.last    = cep;
		state.pending = cep;

		if ( input ) {
			input.setAttribute( 'aria-busy', 'true' );
		}

		lookup( cep ).then( function ( address ) {
			if ( state.pending !== cep ) {
				return;
			}

			state.pending = null;

			if ( input ) {
				input.removeAttribute( 'aria-busy' );
			}

			// O comprador saiu desse CEP antes da resposta: se ele voltar ao mesmo valor, consulta de novo.
			if ( currentPostcode( target ) !== cep ) {
				if ( state.last === cep ) {
					state.last = '';
				}
				return;
			}

			if ( ! address || ( fromLoad && hasForeignAddress( target, state ) ) ) {
				return;
			}

			if ( target.mode === 'classic' ) {
				fillClassic( target.type, address, state );
			} else {
				fillBlocks( target.type, address, state );
			}
		} );
	}

	function onPostcodeChange( event ) {
		var input  = event.target;
		var target = input && input.id ? POSTCODE_INPUTS[ input.id ] : null;

		if ( ! target ) {
			return;
		}

		var key = formKey( target );

		// No foco, o valor ainda é o que veio preenchido (endereço salvo) e não deve ser consultado.
		if ( event.type === 'focusin' ) {
			formState( key, input.value );
			return;
		}

		var state = formState( key, '' );
		var cep   = normalize( input.value );

		if ( cep.length !== 8 || cep === state.last ) {
			return;
		}

		var canLookup = target.mode === 'classic'
			? !! window.jQuery && classicCanLookup( target.type )
			: blocksCanLookup( target.type );

		if ( canLookup ) {
			startLookup( target, state, cep );
		}
	}

	/*
	 * Carga da página: CEP que já veio preenchido (ex.: frete calculado no carrinho) só é consultado
	 * com logradouro, bairro e cidade vazios; qualquer um deles com valor (endereço salvo) fica como
	 * está. A UF pré-preenchida é trocada pela do CEP.
	 */

	function evaluateOnLoad( target, cep ) {
		var key   = formKey( target );
		var state = formState( key, '' );

		loadEvaluated[ key ] = true;

		if ( cep.length !== 8 ) {
			return;
		}

		// Endereço salvo: o CEP dele conta como já consultado, para redigitar ou colar o mesmo CEP
		// não sobrescrever o cadastro (o focusin não registra mais nada depois que o estado existe).
		if ( hasForeignAddress( target, state ) ) {
			if ( state.pending === null ) {
				state.last = cep;
			}
			return;
		}

		if ( cep !== state.last && state.pending === null ) {
			startLookup( target, state, cep, true );
		}
	}

	function evaluateClassicOnLoad( type ) {
		var $      = window.jQuery;
		var target = POSTCODE_INPUTS[ type + '_postcode' ];
		var field  = document.getElementById( target.id );

		if ( ! $ || ! field || loadEvaluated[ formKey( target ) ] || ! classicCanLookup( type ) ) {
			return;
		}

		evaluateOnLoad( target, normalize( field.value ) );
	}

	function initClassic() {
		if ( ! window.jQuery || ! document.getElementById( 'billing_postcode' ) ) {
			return;
		}

		evaluateClassicOnLoad( 'billing' );
		evaluateClassicOnLoad( 'shipping' );

		// O formulário de entrega só aparece ao marcar "Enviar para outro endereço".
		window.jQuery( document.body ).on( 'change.mePostcode', '#ship-to-different-address-checkbox', function () {
			evaluateClassicOnLoad( 'shipping' );
		} );
	}

	function blocksLoadTypes( data ) {
		var cart     = data.select( CART_STORE );
		var checkout = data.select( CHECKOUT_STORE );

		if ( typeof cart.getNeedsShipping === 'function' && ! cart.getNeedsShipping() ) {
			return [ 'billing' ];
		}

		// Com "Usar o mesmo endereço para cobrança", o preenchimento da entrega já vai para a cobrança.
		if ( checkout && typeof checkout.getUseShippingAsBilling === 'function' && checkout.getUseShippingAsBilling() ) {
			return [ 'shipping' ];
		}

		return [ 'shipping', 'billing' ];
	}

	/**
	 * O primeiro estado do store pode vir do localStorage (carrinho de uma sessão anterior); só o
	 * getCartData resolvido traz o endereço do servidor. Sem esse seletor, só vale estado posterior
	 * à carga do script.
	 */
	function blocksCartResolved( data, isInitialState ) {
		var cart = data.select( CART_STORE );

		return typeof cart.hasFinishedResolution === 'function'
			? !! cart.hasFinishedResolution( 'getCartData' )
			: ! isInitialState;
	}

	// Avalia cada formulário no primeiro estado resolvido do store em que o endereço já tem CEP;
	// devolve true quando não há mais nada a avaliar.
	function evaluateBlocksOnLoad( data, isInitialState ) {
		if ( ! blocksCartResolved( data, isInitialState ) ) {
			return false;
		}

		var types = blocksLoadTypes( data );

		types.forEach( function ( type ) {
			var target = POSTCODE_INPUTS[ type + '-postcode' ];

			if ( loadEvaluated[ formKey( target ) ] ) {
				return;
			}

			var address = blocksAddress( data, type );

			if ( ! normalize( address.postcode ) ) {
				return;
			}

			if ( address.country !== 'BR' ) {
				loadEvaluated[ formKey( target ) ] = true;
				return;
			}

			evaluateOnLoad( target, normalize( address.postcode ) );
		} );

		return types.every( function ( type ) {
			return loadEvaluated[ formKey( POSTCODE_INPUTS[ type + '-postcode' ] ) ];
		} );
	}

	function initBlocks() {
		var data = blocksData();

		if ( ! data || typeof data.subscribe !== 'function' || document.getElementById( 'billing_postcode' ) ) {
			return;
		}

		if ( evaluateBlocksOnLoad( data, true ) ) {
			return;
		}

		var unsubscribe = data.subscribe( function () {
			if ( evaluateBlocksOnLoad( data, false ) && typeof unsubscribe === 'function' ) {
				unsubscribe();
			}
		}, CART_STORE );
	}

	function init() {
		initClassic();
		initBlocks();
	}

	document.addEventListener( 'focusin', onPostcodeChange, true );
	document.addEventListener( 'input', onPostcodeChange, true );
	document.addEventListener( 'change', onPostcodeChange, true );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
