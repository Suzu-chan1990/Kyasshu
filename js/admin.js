/* Kyasshu admin page: confirm dialogs, rule switcher, select-on-click, toast. */
( function () {
    'use strict';

    // Buttons with data-kys-confirm ask before their form is sent
    document.addEventListener( 'click', function ( e ) {
        var btn = e.target.closest ? e.target.closest( '[data-kys-confirm]' ) : null;
        if ( btn && ! window.confirm( btn.getAttribute( 'data-kys-confirm' ) ) ) {
            e.preventDefault();
        }
    } );

    // Switch between the nginx and Apache rules without reloading the page
    document.querySelectorAll( '[data-kys-rules]' ).forEach( function ( btn ) {
        btn.addEventListener( 'click', function () {
            var want = btn.getAttribute( 'data-kys-rules' );
            document.querySelectorAll( '[data-kys-rules]' ).forEach( function ( b ) { b.classList.toggle( 'active', b === btn ); } );
            document.querySelectorAll( '[data-kys-panel]' ).forEach( function ( p ) { p.hidden = p.getAttribute( 'data-kys-panel' ) !== want; } );
        } );
    } );

    // A click into the rules selects them for copying
    document.querySelectorAll( '[data-kys-select]' ).forEach( function ( t ) {
        t.addEventListener( 'click', function () { t.select(); } );
    } );

    // The toast fades out after four seconds
    var toast = document.getElementById( 'kys-toast' );
    if ( toast ) {
        setTimeout( function () { toast.style.opacity = '0'; }, 4000 );
    }
} )();
