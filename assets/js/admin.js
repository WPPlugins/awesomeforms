( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.awesomeforms-copy' ) : null;
		if ( ! button || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( button.getAttribute( 'data-copy' ) ).then( function () {
			var label = button.textContent;
			button.textContent = '✓';
			setTimeout( function () { button.textContent = label; }, 1500 );
		} );
	} );
} )();

( function () {
	'use strict';

	var run = document.querySelector( '.awesomeforms-migration-run' );
	if ( ! run ) {
		return;
	}

	var failures = 0;

	function show( error ) {
		var box = run.querySelector( '.awesomeforms-migration-error' );
		box.textContent = error;
		box.hidden = ! error;
	}

	function step() {
		var body = new FormData();
		body.append( 'action', 'awesomeforms_migration_step' );
		body.append( '_ajax_nonce', run.getAttribute( 'data-nonce' ) );

		fetch( run.getAttribute( 'data-ajax' ), { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( result ) {
				var progress = result.data || {};
				( progress.forms || [] ).forEach( function ( form ) {
					var row = run.querySelector( 'tr[data-form="' + form.id + '"]' );
					if ( row ) {
						row.querySelector( 'progress' ).value = form.sent;
						row.querySelector( '.awesomeforms-migration-count' ).textContent = form.sent;
					}
				} );

				if ( progress.finished ) {
					window.location.reload();
					return;
				}

				show( progress.error || '' );
				run.querySelector( '.awesomeforms-migration-plans' ).hidden = ! progress.blocked;
				if ( progress.blocked ) {
					return;
				}

				failures = progress.error ? failures + 1 : 0;
				setTimeout( step, Math.min( 60000, failures * 5000 ) );
			} )
			.catch( function () {
				failures++;
				setTimeout( step, Math.min( 60000, failures * 5000 ) );
			} );
	}

	step();
} )();
