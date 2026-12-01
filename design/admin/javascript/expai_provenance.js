/*!
 * expai - Exponential Intelligence
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * GNU General Public License v2.0 (or any later version)
 *
 * The "Checked" button of the mark "AI - check" (doc/field-provenance.md): sends expai::field_checked for the field
 * and removes the badge. The markup is drawn by content/edit/expai_provenance.tpl and content/view/expai_provenance.tpl:
 * an element with data-exp-ai-provenance="<class attribute id>", data-exp-ai-object, -version, -language and
 * data-exp-ai-done (the announcement), holding a button with data-action="checked". Needs expai.js (ExpAi.api).
 */
(function ( window, document ) {
    'use strict';

    var live = null;

    /** @return Element polite live region that announces the result */
    function region() {
        if ( !live ) {
            live = document.createElement( 'div' );
            live.className = 'exp-ai-visually-hidden';
            live.setAttribute( 'role', 'status' );
            live.setAttribute( 'aria-live', 'polite' );
            document.body.appendChild( live );
        }
        return live;
    }

    function checked( box, button ) {
        var ExpAi = window.ExpAi;
        if ( button.disabled ) {
            return;
        }
        if ( !ExpAi || !ExpAi.api ) {
            region().textContent = box.getAttribute( 'data-exp-ai-error' ) || '';
            return;
        }
        button.disabled = true;
        ExpAi.api( 'field_checked', {
            object_id: box.getAttribute( 'data-exp-ai-object' ),
            version: box.getAttribute( 'data-exp-ai-version' ),
            language: box.getAttribute( 'data-exp-ai-language' ),
            attribute_id: box.getAttribute( 'data-exp-ai-provenance' )
        } ).then( function () {
            var text = box.getAttribute( 'data-exp-ai-done' ) || '';
            if ( box.parentNode ) {
                box.parentNode.removeChild( box );
            }
            region().textContent = text;
        }, function ( error ) {
            button.disabled = false;
            region().textContent = error && error.message ? error.message : ( box.getAttribute( 'data-exp-ai-error' ) || '' );
        } );
    }

    document.addEventListener( 'click', function ( event ) {
        var button = event.target && event.target.closest ? event.target.closest( '[data-exp-ai-provenance] [data-action="checked"]' ) : null;
        if ( button ) {
            event.preventDefault();
            checked( button.closest( '[data-exp-ai-provenance]' ), button );
        }
    } );
}( window, document ) );
