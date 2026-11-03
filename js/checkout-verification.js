( function ( window, document, $ ) {
	'use strict';

	if ( window.wcBlacklistCheckoutVerificationController ) {
		return;
	}

	var config = window.wcBlacklistCheckoutVerification || {};
	var view = window.WCBlacklistCheckoutVerificationView;
	if ( ! view ) {
		return;
	}
	var state = { ready: true, required: false, channels: [], active_channel: '' };
	var root = null;
	var nativeHosts = [];
	var hostSequence = 0;
	var fallbackRoot = null;
	var modal = null;
	var opener = null;
	var modalOpen = false;
	var requestSequence = 0;
	var mutationSequence = 0;
	var mutationOwner = null;
	var latestStatusRequest = 0;
	var presentationMessage = '';
	var presentationMessageType = 'status';
	var refreshTimer = null;
	var cooldownTimer = null;
	var validationId = 'yobm-checkout-verification';
	var channelRevisions = {};
	// Authority may remain unresolved after the single queued recovery has failed.
	var refreshNeeded = true;
	var refreshQueued = false;
	var statusPending = 0;
	var acceptedStatus = 0;
	var observedContext = '';
	var resendIntent = false;
	var codeDraft = null;
	var renderedDraftKey = '';
	var renderedBusy = false;
	var submitButtons = [];
	var releaseBlocksSubmit = null;
	var blocksSubmitUnavailable = false;
	var submitLifecycleBound = false;
	var submitFrame = null;
	var submitSuspended = false;

	function authorityBusy() {
		return mutationBusy() || statusPending !== 0 || refreshQueued || resendIntent;
	}

	function observeContext() {
		var current = JSON.stringify( checkoutContext() );
		var changed = observedContext && observedContext !== current;
		if ( changed ) {
			setMessage( '' );
			scheduleRefresh();
		}
		observedContext = current;
		return changed;
	}

	function fieldValue( names ) {
		var element;
		for ( var index = 0; index < names.length; index++ ) {
			element = document.querySelector( names[ index ] );
			if ( element && typeof element.value !== 'undefined' ) {
				return String( element.value || '' );
			}
		}
		return '';
	}

	function checkoutContext() {
		return {
			billing_email: fieldValue( [ '[name="billing_email"]', '#email', '#billing-email' ] ),
			billing_phone: fieldValue( [ '[name="billing_phone"]', '#phone', '#billing-phone' ] ),
			billing_dial_code: fieldValue( [ '[name="billing_dial_code"]' ] ),
			billing_country: fieldValue( [ '[name="billing_country"]', '#billing-country' ] ),
			billing_first_name: fieldValue( [ '[name="billing_first_name"]', '#billing-first_name' ] ),
			billing_last_name: fieldValue( [ '[name="billing_last_name"]', '#billing-last_name' ] ),
			billing_address_1: fieldValue( [ '[name="billing_address_1"]', '#billing-address_1' ] ),
			billing_address_2: fieldValue( [ '[name="billing_address_2"]', '#billing-address_2' ] ),
			billing_city: fieldValue( [ '[name="billing_city"]', '#billing-city' ] ),
			billing_state: fieldValue( [ '[name="billing_state"]', '#billing-state' ] ),
			billing_postcode: fieldValue( [ '[name="billing_postcode"]', '#billing-postcode' ] ),
			shipping_phone: fieldValue( [ '[name="shipping_phone"]', '#shipping-phone' ] ),
			shipping_dial_code: fieldValue( [ '[name="shipping_dial_code"]' ] ),
			shipping_country: fieldValue( [ '[name="shipping_country"]', '#shipping-country' ] )
		};
	}

	function mutationBusy() {
		return mutationOwner !== null;
	}

	function randomRequestId() {
		var bytes = new Uint8Array( 16 );
		if ( window.crypto && typeof window.crypto.getRandomValues === 'function' ) {
			window.crypto.getRandomValues( bytes );
			return Array.prototype.map.call( bytes, function ( value ) {
				return value.toString( 16 ).padStart( 2, '0' );
			} ).join( '' );
		}
		return String( Date.now() ) + String( Math.random() ).replace( /\D/g, '' ).padEnd( 16, '0' ).slice( 0, 16 );
	}

	function channelFromState( projected, channelId ) {
		return ( projected.channels || [] ).find( function ( item ) { return item.id === channelId; } ) || null;
	}

	function stateIsFresh( projected, authoritativeStatus ) {
		return ! ( projected.channels || [] ).some( function ( channel ) {
			var previous = channelRevisions[ channel.id ];
			var scope = channel.state_scope || '';
			if ( ! previous ) { return ! authoritativeStatus; }
			if ( scope !== previous.scope ) { return ! authoritativeStatus; }
			// Legacy counterparts lack row scope. Only an eligible status may rehydrate.
			return Number( channel.state_revision || 0 ) < previous.revision && !( authoritativeStatus && ! scope );
		} );
	}

	function applyState( projected, authoritativeStatus ) {
		if ( ! projected || ! Array.isArray( projected.channels ) || typeof projected.ready !== 'boolean' || typeof projected.required !== 'boolean' ||
			( projected.required && ! projected.ready && ! channelFromState( projected, projected.active_channel ) ) || ! stateIsFresh( projected, authoritativeStatus ) ) { return false; }
		( projected.channels || [] ).forEach( function ( channel ) {
			channelRevisions[ channel.id ] = { scope: channel.state_scope || '', revision: Number( channel.state_revision || 0 ) };
		} );
		captureDraft();
		state = projected;
		if ( codeDraft && codeDraft.key !== draftKey() ) { codeDraft = null; }
		return true;
	}

	function request( operation, channel, code ) {
		captureDraft();
		observeContext();
		var mutating = operation !== 'status';
		if ( mutating && mutationBusy() ) {
			return Promise.reject( new Error( config.labels.working ) );
		}
		var requestToken = ++requestSequence;
		var requestId = randomRequestId();
		var contextAtStart = checkoutContext();
		var contextSnapshot = JSON.stringify( contextAtStart );
		var expectedChannel = channelFromState( state, channel );
		var mutationGenerationAtStart = mutationSequence;
		var statusOverlappedMutation = ! mutating && mutationBusy();
		var applicationFailure = false;
		if ( mutating ) {
			mutationSequence++;
			mutationGenerationAtStart = mutationSequence;
			mutationOwner = requestToken;
		} else {
			latestStatusRequest = requestToken;
			statusPending = requestToken;
			refreshNeeded = true;
			window.clearTimeout( refreshTimer );
			refreshTimer = null;
			// Consume this attempt; only an overlap/context change may queue another.
			refreshQueued = statusOverlappedMutation;
		}
		render();

		var payload = new URLSearchParams();
		payload.append( 'action', config.action );
		payload.append( 'security', config.nonce );
		payload.append( 'operation', operation );
		payload.append( 'channel', channel || '' );
		payload.append( 'code', code || '' );
		payload.append( 'context', contextSnapshot );
		if ( mutating ) {
			payload.append( 'request_id', requestId );
			if ( expectedChannel && expectedChannel.state_scope ) { payload.append( 'expected_scope', expectedChannel.state_scope ); }
			payload.append( 'expected_revision', expectedChannel ? Number( expectedChannel.state_revision || 0 ) : 0 );
			payload.append( 'expected_generation', expectedChannel ? Number( expectedChannel.generation || 0 ) : 0 );
			payload.append( 'expected_challenge_id', expectedChannel ? String( expectedChannel.challenge_id || '' ) : '' );
		}

		function canApplyStatus() {
			return contextSnapshot === JSON.stringify( checkoutContext() ) && ! statusOverlappedMutation &&
				! mutationBusy() &&
				mutationGenerationAtStart === mutationSequence &&
				requestToken === latestStatusRequest;
		}

		function send() {
			return window.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: payload.toString()
			} );
		}

		return send().catch( function () {
			return send();
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( response ) {
			var responseState = response && response.data && response.data.state ? response.data.state : null;
			var contextUnchanged = contextSnapshot === JSON.stringify( checkoutContext() );
			var shouldApply = !! responseState && ( mutating ? contextUnchanged && mutationOwner === requestToken && mutationGenerationAtStart === mutationSequence && stateIsFresh( responseState ) : canApplyStatus() );
			if ( ! response || ! response.success ) {
				applicationFailure = shouldApply && !! responseState;
				if ( shouldApply && responseState ) {
					shouldApply = applyState( responseState, ! mutating );
				}
				if ( mutating && ! shouldApply ) { scheduleRefresh(); }
				throw new Error( response && response.data && response.data.message ? response.data.message : 'Verification request failed.' );
			}
			if ( shouldApply && response.data && response.data.state ) {
				shouldApply = applyState( response.data.state, ! mutating );
			}
			if ( mutating && ! shouldApply ) {
				scheduleRefresh();
			}
			if ( ! mutating && ! shouldApply && canApplyStatus() ) {
				setMessage( 'Verification request failed.', true );
			}
			if ( ! mutating && shouldApply && responseState ) {
				refreshNeeded = false;
				acceptedStatus = requestToken;
			}
			if ( shouldApply ) {
				var message = response.data && response.data.message ? response.data.message : '';
				if ( operation === 'issue' ) { message = config.labels.requestAccepted || 'Verification request accepted.'; }
				if ( operation === 'resend' ) { message = config.labels.replacementAccepted || 'Replacement requested.'; }
				setMessage( message );
			}
			return state;
		} ).catch( function ( error ) {
			// A known application error with an accepted projection needs no transport recovery.
			if ( mutating && ! applicationFailure ) { scheduleRefresh(); }
			if ( ( mutating && contextSnapshot === JSON.stringify( checkoutContext() ) && mutationOwner === requestToken ) || ( ! mutating && canApplyStatus() ) ) {
				setMessage( error.message || 'Verification request failed.', true );
			}
			throw error;
		} ).finally( function () {
			if ( mutating && mutationOwner === requestToken ) {
				mutationOwner = null;
			}
			if ( ! mutating && statusPending === requestToken ) { statusPending = 0; }
			queueRefresh();
			render();
		} );
	}

	function activeChannel() {
		return view.activeChannel( state );
	}

	function setMessage( message, isError ) {
		presentationMessage = message || '';
		presentationMessageType = isError ? 'error' : 'status';
		if ( root ) {
			root.dataset.message = presentationMessage;
			root.dataset.messageType = presentationMessageType;
		}
	}

	function updateValidationStore() {
		if ( ! window.wp || ! wp.data || ! root || root.dataset.yobmContext !== 'blocks' ) {
			return;
		}
		var dispatcher = wp.data.dispatch( 'wc/store/validation' );
		if ( ! dispatcher ) {
			return;
		}
		if ( state.ready && ! refreshNeeded && typeof dispatcher.clearValidationError === 'function' ) {
			dispatcher.clearValidationError( validationId );
		} else if ( ( ! state.ready || refreshNeeded ) && typeof dispatcher.setValidationErrors === 'function' ) {
			var errors = {};
			errors[ validationId ] = view.validationError( Object.assign( {}, state, { ready: false } ), config.labels || {} );
			dispatcher.setValidationErrors( errors );
		}
	}

	function submitBlocked() {
		return ! submitSuspended && !! root && root.isConnected !== false && ( refreshNeeded || ( state.required && ! state.ready ) );
	}

	function restoreSubmitButtons() {
		submitButtons.forEach( function ( record ) {
			var button = record.button;
			if ( record.changedAria && button.getAttribute( 'aria-disabled' ) === 'true' ) {
				if ( record.aria === null ) { button.removeAttribute( 'aria-disabled' ); }
				else { button.setAttribute( 'aria-disabled', record.aria ); }
			}
			if ( record.addedClass ) { button.classList.remove( 'yobm-verification-submit-disabled' ); }
		} );
		submitButtons = [];
	}

	function syncSubmitAvailability() {
		var blocked = submitBlocked();
		var blocks = root && root.dataset.yobmContext === 'blocks';
		var dispatcher = blocks && window.wp && window.wp.data ? window.wp.data.dispatch( 'wc/store/checkout' ) : null;
		var nativeDisable = dispatcher && typeof dispatcher.disableCheckoutFor === 'function' && ! blocksSubmitUnavailable;
		if ( releaseBlocksSubmit && ( ! blocked || ! nativeDisable ) ) {
			var release = releaseBlocksSubmit;
			releaseBlocksSubmit = null;
			release();
		}

		if ( ! blocked ) {
			restoreSubmitButtons();
			return;
		}
		// ARIA presentation also covers native button replacement; never use DOM as verification authority.
		var button = document.querySelector( blocks ? '.wc-block-components-checkout-place-order-button' : '#place_order' );
		if ( submitButtons.length && submitButtons[0].button !== button ) { restoreSubmitButtons(); }
		if ( button ) {
			if ( ! submitButtons.length ) {
				var aria = button.getAttribute( 'aria-disabled' );
				submitButtons.push( { button: button, aria: aria, changedAria: aria !== 'true', addedClass: ! button.classList.contains( 'yobm-verification-submit-disabled' ) } );
			}
			// A Woo render may have replaced its temporary ARIA state since our last pass.
			if ( button.getAttribute( 'aria-disabled' ) !== 'true' ) {
				submitButtons[0].aria = button.getAttribute( 'aria-disabled' );
				submitButtons[0].changedAria = true;
			}
			button.setAttribute( 'aria-disabled', 'true' );
			button.classList.add( 'yobm-verification-submit-disabled' );
		}
		// Capture presentation ownership before Woo's native action changes its button.
		if ( blocked && nativeDisable && ! releaseBlocksSubmit ) {
			var finish;
			var pending = new Promise( function ( resolve ) { finish = resolve; } );
			releaseBlocksSubmit = finish;
			try {
				Promise.resolve( dispatcher.disableCheckoutFor( function () { return pending; } ) ).catch( function () {
					blocksSubmitUnavailable = true;
					syncSubmitAvailability();
				} );
			} catch ( error ) {
				blocksSubmitUnavailable = true;
				syncSubmitAvailability();
				return;
			}
		}
	}

	function bindSubmitAvailability() {
		if ( submitLifecycleBound ) { return; }
		submitLifecycleBound = true;
		function preventSubmitActivation( event ) {
			if ( event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ' ) { return; }
			var target = event.target && event.target.closest ? event.target.closest( '#place_order, .wc-block-components-checkout-place-order-button' ) : null;
			if ( ! target ) { return; }
			if ( observeContext() ) { render(); }
			if ( submitBlocked() ) {
				syncSubmitAvailability();
				event.preventDefault();
				event.stopImmediatePropagation();
			}
		}
		document.addEventListener( 'click', preventSubmitActivation, true );
		document.addEventListener( 'keydown', preventSubmitActivation, true );
		if ( window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function' && window.requestAnimationFrame ) {
			window.wp.data.subscribe( function () {
				if ( submitFrame !== null ) { return; }
				// One frame per store change, for React button replacement; no polling.
				submitFrame = window.requestAnimationFrame( function () { submitFrame = null; syncSubmitAvailability(); } );
			} );
		}
		if ( window.addEventListener ) {
			window.addEventListener( 'pagehide', function () { submitSuspended = true; syncSubmitAvailability(); } );
			window.addEventListener( 'pageshow', function ( event ) {
				if ( event.persisted ) {
					submitSuspended = false;
					request( 'status', '' ).catch( function () {} );
				}
			} );
		}
	}

	function draftKey() {
		var channel = activeChannel();
		return channel && ! state.ready && channel.challenge_id
			? JSON.stringify( [ channel.id, channel.state_scope || channel.identity_token || '', channel.challenge_id, Number( channel.generation || 0 ) ] ) : '';
	}

	function focusSelector() {
		if ( ! root || ! document.activeElement || ! root.contains( document.activeElement ) ) { return ''; }
		var selectors = [ '.yobm-verification-code', '.yobm-verification-verify', '.yobm-verification-resend', '.yobm-verification-close' ];
		for ( var index = 0; index < selectors.length; index++ ) {
			if ( document.activeElement.matches( selectors[ index ] ) ) { return selectors[ index ]; }
		}
		return '';
	}

	function captureDraft() {
		var key = draftKey();
		var input = root && root.querySelector( '.yobm-verification-code' );
		if ( ! key || ! input || refreshNeeded || renderedDraftKey !== key ) { return; }
		var focus = renderedBusy ? '' : focusSelector();
		codeDraft = { key: key, value: input.value || '', focus: focus || ( codeDraft && codeDraft.key === key ? codeDraft.focus : '' ) };
	}

	function restoreDraft( previousFocus ) {
		if ( refreshNeeded || ! codeDraft || codeDraft.key !== draftKey() ) { return; }
		var input = root.querySelector( '.yobm-verification-code' );
		if ( input ) { input.value = codeDraft.value; }
		var selector = previousFocus || codeDraft.focus;
		var target = selector && root.querySelector( selector );
		if ( target && ! target.disabled && ( config.mode !== 'popup_modal' || modalOpen ) ) { target.focus(); }
	}

	function restoreOpenerFocus() {
		document.body.classList.remove( 'yobm-verification-modal-open' );
		if ( opener && opener.isConnected === false && root ) {
			opener = root.querySelector( '.yobm-verification-open' ) || opener;
		}
		if ( opener && typeof opener.focus === 'function' ) {
			opener.focus();
		}
		opener = null;
	}

	function syncTriggerState() {
		if ( ! root ) {
			return;
		}
		var trigger = root.querySelector( '.yobm-verification-open' );
		if ( trigger ) {
			trigger.setAttribute( 'aria-expanded', modalOpen ? 'true' : 'false' );
		}
	}

	function syncModalState( previousFocus ) {
		if ( ! modal ) {
			if ( modalOpen ) {
				modalOpen = false;
				restoreOpenerFocus();
			}
			return;
		}
		modal.hidden = ! modalOpen;
		syncTriggerState();
		if ( ! modalOpen ) {
			document.body.classList.remove( 'yobm-verification-modal-open' );
			return;
		}
		document.body.classList.add( 'yobm-verification-modal-open' );
		var focusTarget = previousFocus ? modal.querySelector( previousFocus ) : null;
		if ( ! focusTarget || focusTarget.disabled ) {
			focusTarget = modal.querySelector( '.yobm-verification-code:not([disabled]), button:not([disabled]), [tabindex="-1"]' );
		}
		if ( focusTarget ) {
			focusTarget.focus();
		}
	}

	function updateCooldownPresentation() {
		if ( ! root ) {
			return;
		}
		var remaining = refreshNeeded ? 0 : view.resendRemaining( state );
		var button = root.querySelector( '.yobm-verification-resend' );
		var status = root.querySelector( '.yobm-verification-resend-status' );
		if ( button ) {
			button.disabled = authorityBusy() || ( ! refreshNeeded && remaining > 0 );
		}
		if ( status ) {
			status.hidden = remaining <= 0;
			status.textContent = remaining > 0
				? String( config.labels.resendIn || 'Resend in %ds.' ).replace( '%d', remaining )
				: '';
		}
	}

	function scheduleCooldownTick() {
		window.clearTimeout( cooldownTimer );
		cooldownTimer = null;
		if ( refreshNeeded || view.resendRemaining( state ) <= 0 ) {
			return;
		}
		cooldownTimer = window.setTimeout( function () {
			updateCooldownPresentation();
			scheduleCooldownTick();
		}, 1000 );
	}

	function render() {
		if ( ! root ) {
			return;
		}
		observeContext();
		var previousFocus = ! renderedBusy && renderedDraftKey && renderedDraftKey === draftKey() ? focusSelector() : '';
		captureDraft();
		var projected = state;
		if ( refreshNeeded ) {
			projected = Object.assign( {}, state, { ready: false, channels: ( state.channels || [] ).map( function ( channel ) {
				return Object.assign( {}, channel, { masked_destination: '', resend_available_at: 0 } );
			} ) } );
		}
		var message = presentationMessage;
		var messageClass = presentationMessageType === 'error' ? ' yobm-is-error' : '';
		renderedBusy = authorityBusy();
		root.innerHTML = view.render(
			projected,
			config.mode,
			config.labels,
			renderedBusy,
			message,
			messageClass !== '',
			undefined,
			root.dataset.yobmContext || 'classic',
			root.dataset.yobmHost || 'classic',
			refreshNeeded
		);
		renderedDraftKey = refreshNeeded ? '' : draftKey();
		modal = root.querySelector( '.yobm-verification-dialog' );
		syncModalState( previousFocus );
		restoreDraft( previousFocus );
		updateCooldownPresentation();
		scheduleCooldownTick();
		updateValidationStore();
		syncSubmitAvailability();
	}

	function openModal( trigger ) {
		if ( ! modal ) {
			return;
		}
		opener = trigger || document.activeElement;
		modalOpen = true;
		modal.hidden = false;
		syncTriggerState();
		document.body.classList.add( 'yobm-verification-modal-open' );
		var focusTarget = modal.querySelector( '.yobm-verification-code:not([disabled]), button:not([disabled]), [tabindex="-1"]' );
		if ( focusTarget ) {
			focusTarget.focus();
		}
		request( 'status', '' ).catch( function () {} );
	}

	function closeModal() {
		modalOpen = false;
		if ( modal ) {
			modal.hidden = true;
		}
		syncTriggerState();
		restoreOpenerFocus();
	}

	function trapFocus( event ) {
		if ( ! modal || modal.hidden || event.key !== 'Tab' ) {
			return;
		}
		var focusable = Array.prototype.slice.call( modal.querySelectorAll( 'button:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])' ) );
		if ( ! focusable.length ) {
			return;
		}
		var first = focusable[ 0 ];
		var last = focusable[ focusable.length - 1 ];
		if ( event.shiftKey && document.activeElement === first ) {
			event.preventDefault();
			last.focus();
		} else if ( ! event.shiftKey && document.activeElement === last ) {
			event.preventDefault();
			first.focus();
		}
	}

	function handleClick( event ) {
		var channel = activeChannel();
		if ( event.target.closest( '.yobm-verification-open' ) ) {
			openModal( event.target );
			return;
		}
		if ( event.target.closest( '.yobm-verification-close, .yobm-verification-backdrop' ) ) {
			closeModal();
			return;
		}
		if ( authorityBusy() || resendIntent ) {
			return;
		}
		if ( event.target.closest( '.yobm-verification-verify' ) && channel && ! refreshNeeded ) {
			var input = root.querySelector( '.yobm-verification-code' );
			request( 'verify', channel.id, input ? input.value : '' ).catch( function () {} );
		} else if ( event.target.closest( '.yobm-verification-resend' ) ) {
			if ( ! refreshNeeded && channel && channel.challenge_id && view.resendRemaining( state ) > 0 ) { return; }
			var intentScope = ! refreshNeeded && channel ? channel.state_scope || '' : '';
			var intentChallenge = ! refreshNeeded && channel ? channel.challenge_id || '' : '';
			var replacementIntent = ! refreshNeeded && channel && !! channel.challenge_id;
			var intentContext = JSON.stringify( checkoutContext() );
			var intentChannel = channel ? channel.id : '';
			var previousStatus = acceptedStatus;
			resendIntent = true;
			request( 'status', '' ).then( function () {
				var current = activeChannel();
				if ( acceptedStatus <= previousStatus || refreshNeeded || intentContext !== JSON.stringify( checkoutContext() ) ||
					! current || ( intentChannel && current.id !== intentChannel ) || ( intentScope && current.state_scope !== intentScope ) ||
					( intentChallenge && current.challenge_id && current.challenge_id !== intentChallenge ) || current.locked || ( replacementIntent && view.resendRemaining( state ) > 0 ) ) { return; }
				// Pending/uncertain dispatch keeps the server's normal resend/lease semantics.
				var operation = replacementIntent && current.challenge_id ? 'resend' : 'issue';
				return request( operation, current.id );
			} ).catch( function () {} ).finally( function () {
				resendIntent = false;
				render();
			} );
		}
	}

	function queueRefresh() {
		if ( ! refreshQueued || refreshTimer !== null || mutationBusy() || statusPending ) { return; }
		refreshTimer = window.setTimeout( function () {
			refreshTimer = null;
			if ( mutationBusy() ) { return; }
			request( 'status', '' ).catch( function () {} );
		}, 250 );
	}

	function scheduleRefresh() {
		captureDraft();
		refreshNeeded = true;
		refreshQueued = true;
		queueRefresh();
	}

	function bindRoot( candidate ) {
		if ( ! candidate || candidate.dataset.yobmBound === 'true' ) {
			return;
		}
		candidate.dataset.yobmBound = 'true';
		candidate.addEventListener( 'click', handleClick );
	}

	function activateRoot( candidate ) {
		if ( ! candidate ) {
			return;
		}
		if ( root && root !== candidate ) {
			captureDraft();
			root.hidden = true;
			root.inert = true;
			root.setAttribute( 'aria-hidden', 'true' );
			root.innerHTML = '';
		}
		if ( fallbackRoot && fallbackRoot !== candidate ) {
			fallbackRoot.hidden = true;
			fallbackRoot.inert = true;
			fallbackRoot.setAttribute( 'aria-hidden', 'true' );
			fallbackRoot.innerHTML = '';
		}
		if ( root !== candidate ) { renderedDraftKey = ''; }
		root = candidate;
		root.hidden = false;
		root.inert = false;
		root.removeAttribute( 'aria-hidden' );
		root.dataset.yobmMode = config.mode || 'inline';
		root.dataset.message = presentationMessage;
		root.dataset.messageType = presentationMessageType;
		bindRoot( root );
		render();
	}

	function findFallbackRoot() {
		var roots = typeof document.querySelectorAll === 'function'
			? document.querySelectorAll( '.yobm-checkout-verification-root' )
			: [];
		for ( var index = 0; index < roots.length; index++ ) {
			if ( roots[ index ].dataset.yobmHost !== 'native' ) {
				return roots[ index ];
			}
		}
		return document.querySelector( '.yobm-checkout-verification-root' );
	}

	function connectedNativeHosts() {
		nativeHosts = nativeHosts.filter( function ( record ) {
			return record.element && record.element.isConnected !== false;
		} );
		return nativeHosts.slice().sort( function ( left, right ) {
			var leftTree = left.element.dataset.yobmPlacement === 'tree' ? 0 : 1;
			var rightTree = right.element.dataset.yobmPlacement === 'tree' ? 0 : 1;
			return leftTree === rightTree ? left.sequence - right.sequence : leftTree - rightTree;
		} );
	}

	function electHost() {
		var candidates = connectedNativeHosts();
		var elected = candidates.length ? candidates[0].element : null;
		candidates.forEach( function ( record ) {
			var candidate = record.element;
			if ( candidate !== elected ) {
				candidate.hidden = true;
				candidate.inert = true;
				candidate.setAttribute( 'aria-hidden', 'true' );
				candidate.innerHTML = '';
			}
		} );
		return elected || ( fallbackRoot && fallbackRoot.isConnected !== false ? fallbackRoot : null );
	}

	function attachHost( candidate ) {
		if ( ! candidate ) {
			return;
		}
		bindSubmitAvailability();
		if ( candidate.dataset.yobmHost === 'native' ) {
			if ( ! nativeHosts.some( function ( record ) { return record.element === candidate; } ) ) {
				nativeHosts.push( { element: candidate, sequence: ++hostSequence } );
			}
		} else {
			fallbackRoot = candidate;
		}
		activateRoot( electHost() );
	}

	function detachHost( candidate ) {
		nativeHosts = nativeHosts.filter( function ( record ) { return record.element !== candidate; } );
		if ( candidate === fallbackRoot ) {
			fallbackRoot = null;
		}
		if ( candidate === root ) {
			captureDraft();
			fallbackRoot = fallbackRoot && fallbackRoot.isConnected !== false ? fallbackRoot : findFallbackRoot();
			root = null;
			syncSubmitAvailability();
			var elected = electHost();
			if ( elected && elected !== candidate ) {
				activateRoot( elected );
			}
		}
	}

	function refreshHost() {
		fallbackRoot = findFallbackRoot();
		activateRoot( electHost() );
	}

	function init() {
		( window.wcBlacklistCheckoutVerificationPendingHosts || [] ).forEach( function ( candidate ) {
			attachHost( candidate );
		} );
		window.wcBlacklistCheckoutVerificationPendingHosts = [];
		fallbackRoot = findFallbackRoot();
		if ( ! fallbackRoot && ! connectedNativeHosts().length ) {
			return;
		}
		bindSubmitAvailability();
		activateRoot( electHost() );
		document.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' && modal && ! modal.hidden ) {
				closeModal();
			} else {
				trapFocus( event );
			}
		} );
		document.addEventListener( 'input', function ( event ) {
			if ( root && root.contains( event.target ) ) { captureDraft(); }
		} );
		document.addEventListener( 'focusin', function ( event ) {
			if ( codeDraft && root && ! root.contains( event.target ) ) { codeDraft.focus = ''; }
		} );
		document.addEventListener( 'change', function ( event ) {
			if ( event.target.matches( '[name^="billing_"], [name^="shipping_"], #email, #phone, [id^="billing-"], [id^="shipping-"]' ) ) {
				if ( observeContext() ) { render(); }
			}
		} );
		if ( $ ) {
			$( document.body ).on( 'updated_checkout', function () {
				observeContext();
				if ( ! refreshNeeded && ! authorityBusy() ) { scheduleRefresh(); }
				refreshHost();
			} );
			$( 'form.checkout' ).on( 'checkout_place_order', function () {
				observeContext();
				if ( submitBlocked() ) {
					render();
					return false;
				}
				// Woo's triggerHandler uses the last defined return value. Preserve another gate's false.
				return;
			} );
		}
		request( 'status', '' ).catch( function () {} );
	}

	window.wcBlacklistCheckoutVerificationController = {
		init: init,
		request: request,
		getState: function () { return state; },
		open: openModal,
		close: closeModal,
		attachHost: attachHost,
		detachHost: detachHost
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}( window, document, window.jQuery ) );
