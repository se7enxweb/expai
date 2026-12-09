/**
 * The prompt panel of the layout editor (expai, doc/layouts.md): an add-on of the editor page (explayouts_ui_api
 * [App] AddOns[], expAiLayoutsPanel). The page loads this file only for a user who may use the panel, with
 * Exponential Intelligence switched on and a provider configured; its values are the JSON data block
 * #explayouts-addon-expai-layouts (the ezjscore address, the longest description, the texts).
 *
 * While a layout is open (#layout/<id>), a button "Describe the page" opens a side panel: the editor writes what the
 * page should hold, "Create proposal" asks expailayouts::generate (a proposal checked by the layout spec service as a
 * dry run; nothing is written), the panel shows the changes to the draft, and "Apply as draft" asks
 * expailayouts::apply, which writes them to the layout's draft. The editor then reloads the layout; publishing stays
 * the editor's usual step. No jQuery, no inline styles: the look is stylesheets/expai_layouts.css with the editor's
 * tokens.
 */
( function () {
    'use strict';

    var dataBlock = document.getElementById( 'explayouts-addon-expai-layouts' );
    if ( !dataBlock ) {
        return;
    }
    var config;
    try {
        config = JSON.parse( dataBlock.textContent || '{}' );
    } catch ( e ) {
        return;
    }
    if ( !config || typeof config.call !== 'string' || !config.call ) {
        return;
    }
    var texts = config.texts || {};
    var maxPrompt = Number( config.max_prompt ) || 2000;

    function t( key, values ) {
        var text = String( texts[key] || key );
        if ( values ) {
            Object.keys( values ).forEach( function ( name ) {
                text = text.split( name ).join( String( values[name] ) );
            } );
        }
        return text;
    }

    /** The layout the editor shows: #layout/<id> or #layout/<id>/<type>[/<locale>], not its preview or type change */
    function currentLayout() {
        var m = /^#layout\/(\d+)(?:\/([^/]*))?/.exec( window.location.hash || '' );
        if ( !m || ( m[2] && /^(preview|change_type|link_zone)$/.test( m[2] ) ) ) {
            return '';
        }
        return m[1];
    }

    function token() {
        var meta = document.querySelector( 'meta[name="ezxform-token"]' );
        return meta ? meta.getAttribute( 'content' ) || '' : '';
    }

    /** POST expailayouts::<fn> through ezjscore; resolves with the content, rejects with { message } */
    function call( fn, fields ) {
        var body = new URLSearchParams();
        body.set( 'ezjscServer_function_arguments', 'expailayouts::' + fn );
        body.set( 'ezxform_token', token() );
        Object.keys( fields ).forEach( function ( name ) {
            body.set( name, fields[name] );
        } );
        return window.fetch( config.call, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': token()
            },
            body: body.toString()
        } ).then( function ( response ) {
            return response.text().then( function ( text ) {
                var json = null;
                try {
                    json = JSON.parse( text );
                } catch ( e ) {
                    json = null;
                }
                if ( !response.ok || !json || typeof json !== 'object' ) {
                    throw { message: t( 'failed' ) + ( response.ok ? '' : ' (HTTP ' + response.status + ')' ) };
                }
                if ( json.error_text ) {
                    throw { message: String( json.error_text ) };
                }
                return json.content || {};
            } );
        }, function () {
            throw { message: t( 'failed' ) };
        } );
    }

    /** An element with a class and text (no markup is ever read from an answer) */
    function el( tag, className, text ) {
        var node = document.createElement( tag );
        if ( className ) {
            node.className = className;
        }
        if ( text !== undefined && text !== null ) {
            node.textContent = String( text );
        }
        return node;
    }

    var state = { busy: false, proposal: '', layout: '' };
    var ui = {};

    function build() {
        ui.launcher = el( 'button', 'expai-ly-launcher', t( 'open' ) );
        ui.launcher.type = 'button';
        ui.launcher.title = t( 'open_title' );
        ui.launcher.setAttribute( 'aria-haspopup', 'dialog' );
        ui.launcher.setAttribute( 'aria-controls', 'expai-ly-panel' );
        ui.launcher.setAttribute( 'aria-expanded', 'false' );
        ui.launcher.hidden = true;

        ui.panel = el( 'aside', 'expai-ly-panel' );
        ui.panel.id = 'expai-ly-panel';
        ui.panel.setAttribute( 'role', 'dialog' );
        ui.panel.setAttribute( 'aria-labelledby', 'expai-ly-title' );
        ui.panel.hidden = true;

        var head = el( 'div', 'expai-ly-head' );
        var title = el( 'h2', 'expai-ly-title', t( 'title' ) );
        title.id = 'expai-ly-title';
        ui.close = el( 'button', 'expai-ly-close', '×' );
        ui.close.type = 'button';
        ui.close.setAttribute( 'aria-label', t( 'close' ) );
        ui.close.title = t( 'close' );
        head.appendChild( title );
        head.appendChild( ui.close );

        var form = el( 'form', 'expai-ly-form' );
        form.noValidate = true;
        var label = el( 'label', 'expai-ly-label', t( 'label' ) );
        label.htmlFor = 'expai-ly-prompt';
        ui.prompt = el( 'textarea', 'expai-ly-prompt' );
        ui.prompt.id = 'expai-ly-prompt';
        ui.prompt.rows = 5;
        ui.prompt.maxLength = maxPrompt;
        ui.prompt.setAttribute( 'aria-describedby', 'expai-ly-hint' );
        var hint = el( 'p', 'expai-ly-hint', t( 'hint' ) );
        hint.id = 'expai-ly-hint';
        ui.generate = el( 'button', 'expai-ly-button expai-ly-primary', t( 'generate' ) );
        ui.generate.type = 'submit';
        form.appendChild( label );
        form.appendChild( ui.prompt );
        form.appendChild( hint );
        form.appendChild( ui.generate );

        ui.status = el( 'p', 'expai-ly-status' );
        ui.status.setAttribute( 'role', 'status' );
        ui.status.setAttribute( 'aria-live', 'polite' );

        ui.result = el( 'div', 'expai-ly-result' );
        ui.result.hidden = true;

        var foot = el( 'p', 'expai-ly-optional', t( 'optional' ) );

        ui.panel.appendChild( head );
        ui.panel.appendChild( form );
        ui.panel.appendChild( ui.status );
        ui.panel.appendChild( ui.result );
        ui.panel.appendChild( foot );

        document.body.appendChild( ui.launcher );
        document.body.appendChild( ui.panel );

        ui.launcher.addEventListener( 'click', function () {
            if ( ui.panel.hidden ) {
                open();
            } else {
                close();
            }
        } );
        ui.close.addEventListener( 'click', close );
        ui.panel.addEventListener( 'keydown', function ( event ) {
            if ( event.key === 'Escape' && !state.busy ) {
                event.stopPropagation();
                close();
            }
        } );
        form.addEventListener( 'submit', function ( event ) {
            event.preventDefault();
            generate();
        } );
    }

    function open() {
        ui.panel.hidden = false;
        ui.launcher.setAttribute( 'aria-expanded', 'true' );
        document.body.classList.add( 'expai-ly-open' );
        ui.prompt.focus();
    }

    function close() {
        ui.panel.hidden = true;
        ui.launcher.setAttribute( 'aria-expanded', 'false' );
        document.body.classList.remove( 'expai-ly-open' );
        ui.launcher.focus();
    }

    function setBusy( busy, text ) {
        state.busy = busy;
        ui.generate.disabled = busy;
        ui.prompt.readOnly = busy;
        ui.panel.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
        if ( ui.apply ) {
            ui.apply.disabled = busy;
        }
        if ( ui.discard ) {
            ui.discard.disabled = busy;
        }
        showStatus( text || '', false );
    }

    function showStatus( text, isError ) {
        ui.status.textContent = text || '';
        ui.status.classList.toggle( 'expai-ly-error', !!isError );
    }

    function clearResult() {
        state.proposal = '';
        ui.result.hidden = true;
        while ( ui.result.firstChild ) {
            ui.result.removeChild( ui.result.firstChild );
        }
        ui.apply = null;
        ui.discard = null;
    }

    function errorList( title, errors ) {
        var box = el( 'div', 'expai-ly-problems' );
        box.appendChild( el( 'h3', 'expai-ly-subtitle', title ) );
        var list = el( 'ul', 'expai-ly-problem-list' );
        errors.forEach( function ( error ) {
            var item = el( 'li', '', ( error.path ? error.path + ': ' : '' ) + ( error.message || error.code || '' ) );
            list.appendChild( item );
        } );
        box.appendChild( list );
        return box;
    }

    var OPS = { add: '+', remove: '−', change: '~', keep: '=' };

    /** The changes as zones with their blocks (diff.zones of expLayoutsCoreSpecDiff), else as lines */
    function diffView( content ) {
        var box = el( 'div', 'expai-ly-diff' );
        box.appendChild( el( 'h3', 'expai-ly-subtitle', t( 'changes' ) ) );
        var diff = content.diff;
        if ( diff && diff.summary ) {
            box.appendChild( el( 'p', 'expai-ly-summary', t( 'summary', { '%added': diff.summary.added || 0, '%removed': diff.summary.removed || 0, '%changed': diff.summary.changed || 0 } ) ) );
        }
        if ( content.changed === false ) {
            box.appendChild( el( 'p', 'expai-ly-summary', t( 'no_changes' ) ) );
            return box;
        }
        if ( diff && diff.zones && typeof diff.zones === 'object' ) {
            Object.keys( diff.zones ).forEach( function ( name ) {
                var zone = diff.zones[name];
                if ( !zone || zone.status === 'unchanged' ) {
                    return;
                }
                var section = el( 'section', 'expai-ly-zone' );
                section.appendChild( el( 'h4', 'expai-ly-zone-name', name ) );
                var list = el( 'ol', 'expai-ly-blocks' );
                ( zone.blocks || [] ).forEach( function ( block ) {
                    var item = el( 'li', 'expai-ly-block expai-ly-op-' + ( OPS[block.op] ? block.op : 'keep' ) );
                    var mark = el( 'span', 'expai-ly-mark', OPS[block.op] || '=' );
                    mark.setAttribute( 'aria-hidden', 'true' );
                    item.appendChild( mark );
                    item.appendChild( el( 'span', 'expai-ly-op', t( 'op_' + ( OPS[block.op] ? block.op : 'keep' ) ) ) );
                    item.appendChild( el( 'span', 'expai-ly-type', block.type || '' ) );
                    if ( block.name ) {
                        item.appendChild( el( 'span', 'expai-ly-name', block.name ) );
                    }
                    if ( block.changes && block.changes.length ) {
                        var changes = el( 'ul', 'expai-ly-fields' );
                        block.changes.slice( 0, 20 ).forEach( function ( change ) {
                            changes.appendChild( el( 'li', '', change.field + ': ' + shown( change.from ) + ' → ' + shown( change.to ) ) );
                        } );
                        item.appendChild( changes );
                    }
                    list.appendChild( item );
                } );
                if ( zone.link && ( zone.link.from || zone.link.to ) ) {
                    list.appendChild( el( 'li', 'expai-ly-block', 'link: ' + shown( zone.link.from ) + ' → ' + shown( zone.link.to ) ) );
                }
                section.appendChild( list );
                box.appendChild( section );
            } );
        } else if ( content.lines && content.lines.length ) {
            var lines = el( 'ul', 'expai-ly-lines' );
            content.lines.forEach( function ( line ) {
                lines.appendChild( el( 'li', '', line ) );
            } );
            box.appendChild( lines );
        }
        return box;
    }

    function shown( value ) {
        if ( value === null || value === undefined || value === '' ) {
            return '—';
        }
        var text = typeof value === 'object' ? JSON.stringify( value ) : String( value );
        return text.length > 120 ? text.slice( 0, 117 ) + '...' : text;
    }

    function generate() {
        if ( state.busy ) {
            return;
        }
        var layout = currentLayout();
        if ( !layout ) {
            showStatus( t( 'no_layout' ), true );
            return;
        }
        var prompt = ui.prompt.value.trim();
        if ( !prompt ) {
            ui.prompt.focus();
            return;
        }
        if ( prompt.length > maxPrompt ) {
            showStatus( t( 'too_long' ), true );
            return;
        }
        clearResult();
        setBusy( true, t( 'generating' ) );
        state.layout = layout;
        call( 'generate', { layout: layout, prompt: prompt } ).then( function ( content ) {
            setBusy( false, '' );
            if ( content.error ) {
                showStatus( content.error, true );
                if ( content.errors && content.errors.length ) {
                    ui.result.appendChild( errorList( t( 'errors' ), content.errors ) );
                    ui.result.hidden = false;
                }
                return;
            }
            state.proposal = String( content.proposal || '' );
            if ( content.note ) {
                ui.result.appendChild( el( 'p', 'expai-ly-note', content.note ) );
            }
            ui.result.appendChild( diffView( content ) );
            if ( content.warnings && content.warnings.length ) {
                ui.result.appendChild( errorList( t( 'warnings' ), content.warnings ) );
            }
            if ( content.model ) {
                ui.result.appendChild( el( 'p', 'expai-ly-model', t( 'model', { '%model': content.model } ) ) );
            }
            var actions = el( 'div', 'expai-ly-actions' );
            ui.apply = el( 'button', 'expai-ly-button expai-ly-primary', t( 'apply' ) );
            ui.apply.type = 'button';
            ui.apply.disabled = !state.proposal || content.changed === false;
            ui.discard = el( 'button', 'expai-ly-button', t( 'discard' ) );
            ui.discard.type = 'button';
            ui.apply.addEventListener( 'click', apply );
            ui.discard.addEventListener( 'click', function () {
                clearResult();
                showStatus( '', false );
                ui.prompt.focus();
            } );
            actions.appendChild( ui.apply );
            actions.appendChild( ui.discard );
            ui.result.appendChild( actions );
            ui.result.hidden = false;
            ui.apply.focus();
        }, function ( error ) {
            setBusy( false, '' );
            showStatus( error && error.message ? error.message : t( 'failed' ), true );
        } );
    }

    function apply() {
        if ( state.busy || !state.proposal ) {
            return;
        }
        setBusy( true, t( 'applying' ) );
        call( 'apply', { proposal: state.proposal } ).then( function ( content ) {
            if ( content.error ) {
                setBusy( false, '' );
                showStatus( content.error, true );
                if ( content.errors && content.errors.length ) {
                    ui.result.appendChild( errorList( t( 'errors' ), content.errors ) );
                }
                if ( content.conflict && ui.apply ) {
                    ui.apply.disabled = true;
                }
                return;
            }
            showStatus( t( 'applied' ), false );
            state.proposal = '';
            // the editor reads the draft again: the same route, loaded anew
            window.setTimeout( function () {
                window.location.reload();
            }, 1200 );
        }, function ( error ) {
            setBusy( false, '' );
            showStatus( error && error.message ? error.message : t( 'failed' ), true );
        } );
    }

    function sync() {
        var layout = currentLayout();
        ui.launcher.hidden = !layout;
        if ( !layout && !ui.panel.hidden ) {
            close();
        }
        if ( layout && state.layout && layout !== state.layout && !state.busy ) {
            clearResult();
            showStatus( '', false );
        }
    }

    function start() {
        build();
        sync();
        window.addEventListener( 'hashchange', sync );
    }

    if ( document.readyState === 'loading' ) {
        document.addEventListener( 'DOMContentLoaded', start );
    } else {
        start();
    }
}() );
