/*!
 * expai - the review of a translation draft (expai/translation_review, doc/translation-review.md)
 * Copyright (C) 1998 - 2026 7x & Exponential Foundation. All rights reserved.
 * GNU General Public License v2.0 (or any later version)
 *
 * Printed by expai/translation_review.tpl (ezscript), no inline code. Takes on the buttons [data-exp-ai-rv-act] and
 * sends the decision through ExpAi.api of expai.js (POST with the form token):
 *   accept        expaitranslation::accept with the blocks the reviewer edited (textareas that differ from the draft)
 *   accept_parts  expaitranslation::accept with the parts chosen: a whole field, or the blocks ticked
 *   reject        expaitranslation::reject with the reason
 * Every refusal of the server is shown as its text; the page is reloaded when a decision went through.
 */
(function ( window, document ) {
    'use strict';

    function start() {
        var ExpAi = window.ExpAi;
        if ( !ExpAi ) {
            return;
        }
        Array.prototype.forEach.call( document.querySelectorAll( '.exp-ai-rv-page' ), function ( page ) {
            if ( page.getAttribute( 'data-exp-ai-ready' ) ) {
                return;
            }
            page.setAttribute( 'data-exp-ai-ready', '1' );
            init( ExpAi, page );
        } );
    }

    function init( ExpAi, page ) {
        var strings = {};
        try { strings = JSON.parse( page.querySelector( '.exp-ai-rv-strings' ).textContent || '{}' ); } catch ( e ) { strings = {}; ( window.console && console.warn && console.warn( 'expai: a configuration block is not valid JSON', e ) ); }
        var note = page.querySelector( '.exp-ai-rv-note' );
        var buttons = Array.prototype.slice.call( page.querySelectorAll( '[data-exp-ai-rv-act]' ) );
        var base = { node: page.getAttribute( 'data-node' ), language: page.getAttribute( 'data-language' ), version: page.getAttribute( 'data-version' ) };

        function setBusy( busy ) {
            buttons.forEach( function ( button ) { button.disabled = busy; } );
        }

        function edits() {
            var out = {};
            Array.prototype.forEach.call( page.querySelectorAll( '[data-exp-ai-rv-edit]' ), function ( area ) {
                if ( area.value === area.defaultValue ) {
                    return;
                }
                var field = area.getAttribute( 'data-exp-ai-rv-edit' );
                out[field] = out[field] || {};
                out[field][area.getAttribute( 'data-index' )] = area.value;
            } );
            return out;
        }

        function parts() {
            var out = {};
            var any = false;
            Array.prototype.forEach.call( page.querySelectorAll( '.exp-ai-rv-field' ), function ( section ) {
                var field = section.getAttribute( 'data-field' );
                var whole = section.querySelector( '[data-exp-ai-rv-field]' );
                if ( whole && whole.checked ) {
                    out[field] = true;
                    any = true;
                    return;
                }
                var blocks = Array.prototype.filter.call( section.querySelectorAll( '[data-exp-ai-rv-block]' ), function ( box ) { return box.checked; } )
                    .map( function ( box ) { return parseInt( box.value, 10 ); } );
                out[field] = blocks.length ? blocks : false;
                any = any || blocks.length > 0;
            } );
            return any ? out : null;
        }

        function send( fn, data ) {
            setBusy( true );
            note.textContent = strings.working || '';
            return ExpAi.api( 'expaitranslation::' + fn, Object.assign( {}, base, data ) ).then( function ( result ) {
                var decision = result && result.decision ? result.decision : { ok: false, text: '' };
                if ( !decision.ok ) {
                    setBusy( false );
                    note.textContent = ( strings.refused || '' ) + ' ' + ( decision.text || decision.reason || '' );
                    return;
                }
                if ( fn === 'reject' ) {
                    note.textContent = strings.rejected || '';
                } else if ( decision.status === 'published' ) {
                    note.textContent = strings.accepted || '';
                } else if ( decision.outcome === 'accept_held' || decision.status === 'pending' ) {
                    note.textContent = strings.held || '';
                } else {
                    note.textContent = strings.accepted_draft || '';
                }
                window.setTimeout( function () { window.location.reload(); }, 900 );
            } ).catch( function ( err ) {
                setBusy( false );
                note.textContent = ( strings.error || '' ) + ' ' + ( err && err.message ? err.message : '' );
            } );
        }

        buttons.forEach( function ( button ) {
            button.disabled = false;
            button.addEventListener( 'click', function () {
                var act = button.getAttribute( 'data-exp-ai-rv-act' );
                if ( act === 'accept' ) {
                    send( 'accept', { edits: JSON.stringify( edits() ) } );
                } else if ( act === 'accept_parts' ) {
                    var chosen = parts();
                    if ( !chosen ) {
                        note.textContent = strings.nothing || '';
                        return;
                    }
                    if ( Object.keys( edits() ).length ) {
                        note.textContent = strings.edits_with_parts || '';
                        return;
                    }
                    send( 'accept', { parts: JSON.stringify( chosen ) } );
                } else if ( act === 'reject' ) {
                    if ( !window.confirm( strings.reject_confirm || '' ) ) {
                        return;
                    }
                    var reason = page.querySelector( '[data-exp-ai-rv-reason]' );
                    send( 'reject', { reason: reason ? reason.value : '' } );
                }
            } );
        } );
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', start );
    } else {
        start();
    }
}( window, document ));
