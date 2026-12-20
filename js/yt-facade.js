/* Kyasshu – YouTube facade: the player is only loaded after a click on the preview image. */
( function () {
    'use strict';
    document.addEventListener( 'click', function ( e ) {
        var wrap = e.target.closest ? e.target.closest( '.kyasshu-yt-facade' ) : null;
        if ( ! wrap || wrap.classList.contains( 'loaded' ) ) return;

        // Only plain YouTube video IDs are accepted
        var vid = wrap.getAttribute( 'data-id' ) || '';
        if ( ! /^[A-Za-z0-9_-]+$/.test( vid ) ) return;

        var iframe = document.createElement( 'iframe' );
        iframe.src = 'https://www.youtube.com/embed/' + vid + '?autoplay=1&rel=0';
        iframe.width = '100%';
        iframe.height = '100%';
        iframe.setAttribute( 'frameborder', '0' );
        iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture';
        iframe.allowFullscreen = true;
        wrap.textContent = '';
        wrap.appendChild( iframe );
        wrap.classList.add( 'loaded' );
    } );
} )();
