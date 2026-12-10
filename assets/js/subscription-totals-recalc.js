/**
 * Subscription Totals Recalculation: behaviour of the Tools tab section.
 *
 * - Keeps Dry Run and Recalculate Totals disabled until Calculate taxes is chosen.
 * - Opens the Preview subscriptions window (a WordPress jQuery UI dialog) and fills it from the
 *   wicket_mship_totals_recalc_preview AJAX action: one page at a time, sortable, with a CSV download.
 *
 * Settings come from `wicketMshipTotalsRecalc` (formId, nonce, csvUrl), set with wp_localize_script() in
 * Settings_Tools::enqueue_scripts(). The window is built from core admin markup, so it needs no CSS of its own.
 */
jQuery( function ( $ ) {
  var config = window.wicketMshipTotalsRecalc;
  var form = config ? document.getElementById( config.formId ) : null;
  if ( ! form ) { return; }
  var ajaxNonce = config.nonce;

  
  // Dry Run and Recalculate Totals stay disabled until the required Calculate taxes choice is made. Preview does not need it. The server checks it again.
  var $taxes = $( '#wicket-mship-totals-recalc-taxes' ), $buttons = $( '.wicket-mship-totals-recalc-run' );
  function sync() { $buttons.prop( 'disabled', ! $taxes.val() ); }
  $taxes.on( 'change', sync );
  sync();

  // ---- Preview subscriptions window (WordPress jQuery UI dialog, core list-table markup inside) ----
  // A scope check only: how many subscriptions match the filters, and one page of them at a time.
  var $dialog = $( '#wicket-mship-totals-recalc-preview' ), fields = [], sortBy = 'id', sortOrder = 'asc', csvUrl = config.csvUrl;
  function fmt( n ) { return Number( n ).toLocaleString( 'en-US' ); }
  function text( s ) { return document.createTextNode( s ); }

  $dialog.dialog( {
    autoOpen: false, modal: true, width: 860, maxHeight: Math.floor( window.innerHeight * 0.88 ),
    draggable: false, resizable: false, closeOnEscape: true, dialogClass: 'wp-dialog',
    title: 'Preview subscriptions',
    // Core's body.modal-open rule stops the page behind the window from scrolling.
    open: function () { $( 'body' ).addClass( 'modal-open' ); },
    close: function () { $( 'body' ).removeClass( 'modal-open' ); },
    buttons: [ { text: 'Close', 'class': 'button', click: function () { $( this ).dialog( 'close' ); } } ]
  } );

  // jQuery UI centers the dialog once, when it opens. The content changes size after that (spinner, then results),
  // so centre it again after every content change and when the window resizes.
  function recenter() {
    if ( ! $dialog.dialog( 'isOpen' ) ) { return; }
    $dialog.dialog( 'option', 'maxHeight', Math.floor( window.innerHeight * 0.88 ) );
    $dialog.dialog( 'option', 'position', { my: 'center', at: 'center', of: window, collision: 'fit' } );
  }
  $( window ).on( 'resize', recenter );

  function renderStatus( type, message ) {
    $dialog.empty().append( $( '<div class="notice notice-' + type + ' inline"></div>' ).append( $( '<p></p>' ).text( message ) ) );
    recenter();
  }

  // One sortable column header, in core's list-table markup. The active column carries "sorted"; the others show the next direction.
  function sortHeader( col, label ) {
    var active = ( col === sortBy ), dir = active ? sortOrder : 'asc';
    return $( '<th scope="col" class="manage-column ' + ( active ? 'sorted ' : 'sortable ' ) + dir + '"></th>' ).append(
      $( '<a href="#" class="wicket-mship-pv-sort"></a>' ).data( 'col', col ).append(
        $( '<span></span>' ).text( label ),
        $( '<span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span>' )
      )
    );
  }

  function renderResult( d ) {
    sortBy = d.orderby; sortOrder = d.order;
    $dialog.empty().append(
      $( '<div class="notice notice-info inline"></div>' ).append( $( '<p></p>' ).text( 'These are the subscriptions a run would recalculate, based on the filters you have set. This list does not show the end result: some may be skipped, and no totals are calculated here. Run a Dry Run to see the end result before you run Recalculate Totals.' ) ),
      $( '<h3></h3>' ).append( $( '<strong></strong>' ).text( fmt( d.total ) ), text( ' of ' ), $( '<strong></strong>' ).text( fmt( d.all_total ) ), text( d.total === 1 ? ' subscription matches these filters' : ' subscriptions match these filters' ) )
    );

    // The filters that decide the scope.
    var $filters = $( '<tbody></tbody>' );
    $.each( d.filters, function ( i, f ) { $filters.append( $( '<tr></tr>' ).append( $( '<td></td>' ).append( $( '<strong></strong>' ).text( f[ 0 ] ) ), $( '<td></td>' ).text( f[ 1 ] ) ) ); } );
    $dialog.append( $( '<table class="widefat striped" role="presentation"></table>' ).append( $filters ) );

    // Core's list-table pager, above the table so paging never needs a scroll inside the window.
    var $pager = $( '<div class="tablenav-pages"></div>' ).append(
      $( '<span class="displaying-num"></span>' ).text( fmt( d.total ) + ( d.total === 1 ? ' item' : ' items' ) ),
      $( '<span class="pagination-links"></span>' ).append(
        $( '<button type="button" class="button prev-page wicket-mship-pv-prev"><span class="screen-reader-text">Previous page</span><span aria-hidden="true">&lsaquo;</span></button>' ).prop( 'disabled', d.page <= 1 ).data( 'page', d.page - 1 ),
        text( ' ' ),
        $( '<span class="paging-input"></span>' ).append( $( '<span class="tablenav-paging-text"></span>' ).text( fmt( d.page ) + ' of ' + fmt( d.pages ) ) ),
        text( ' ' ),
        $( '<button type="button" class="button next-page wicket-mship-pv-next"><span class="screen-reader-text">Next page</span><span aria-hidden="true">&rsaquo;</span></button>' ).prop( 'disabled', d.page >= d.pages ).data( 'page', d.page + 1 )
      )
    );
    $dialog.append( $( '<div class="tablenav top"></div>' ).append(
      $( '<div class="alignleft actions"></div>' ).append( $( '<button type="button" class="button wicket-mship-pv-csv">Download CSV</button>' ).prop( 'disabled', ! d.total ) ),
      $pager
    ) );

    // The page of subscriptions. Customer is not sortable.
    var $head = $( '<tr></tr>' ).append( sortHeader( 'id', 'ID' ), sortHeader( 'status', 'Status' ), $( '<th scope="col"></th>' ).text( 'Customer' ), sortHeader( 'created', 'Created' ), sortHeader( 'total', 'Current total' ) ), $body = $( '<tbody></tbody>' );
    if ( ! d.rows.length ) { $body.append( $( '<tr></tr>' ).append( $( '<td colspan="5"></td>' ).text( 'No subscriptions match these filters.' ) ) ); }
    $.each( d.rows, function ( i, r ) {
      // The ID links to the subscription's edit screen, in a new tab so the window stays open.
      $body.append( $( '<tr></tr>' ).append(
        $( '<td></td>' ).append( $( '<a target="_blank" rel="noopener"></a>' ).attr( 'href', r.url ).text( '#' + r.id ) ),
        $( '<td></td>' ).text( r.status ), $( '<td></td>' ).text( r.customer ), $( '<td></td>' ).text( r.created ), $( '<td></td>' ).text( r.total )
      ) );
    } );
    $dialog.append( $( '<table class="wp-list-table widefat striped"></table>' ).append( $( '<thead></thead>' ).append( $head ), $body ) );
    recenter();
  }

  function load( pageNumber ) {
    var data = fields.concat( [ { name: 'action', value: 'wicket_mship_totals_recalc_preview' }, { name: '_ajax_nonce', value: ajaxNonce }, { name: 'page', value: pageNumber }, { name: 'orderby', value: sortBy }, { name: 'order', value: sortOrder } ] );
    $dialog.find( 'table' ).attr( 'aria-busy', 'true' );
    $.post( ajaxurl, data ).done( function ( response ) {
      if ( response && response.success ) { renderResult( response.data ); }
      else { renderStatus( 'error', ( response && response.data && response.data.message ) || 'The preview failed.' ); }
    } ).fail( function () { renderStatus( 'error', 'The preview request failed. Reload the page and try again.' ); } );
  }

  $dialog.on( 'click', '.wicket-mship-pv-prev, .wicket-mship-pv-next', function () { load( $( this ).data( 'page' ) ); } );
  // A header click sorts the whole result and goes back to page 1; a second click on the same header reverses it.
  $dialog.on( 'click', '.wicket-mship-pv-sort', function ( e ) {
    e.preventDefault();
    var col = $( this ).data( 'col' );
    sortOrder = ( col === sortBy && sortOrder === 'asc' ) ? 'desc' : 'asc';
    sortBy = col;
    load( 1 );
  } );
  $dialog.on( 'click', '.wicket-mship-pv-csv', function () {
    // The server builds the whole list, so the browser only ever holds one page.
    var $f = $( '<form method="post"></form>' ).attr( 'action', csvUrl ).prop( 'hidden', true );
    $.each( fields.concat( [ { name: 'orderby', value: sortBy }, { name: 'order', value: sortOrder } ] ), function ( i, f ) { $f.append( $( '<input type="hidden">' ).attr( 'name', f.name ).val( f.value ) ); } );
    $f.append( $( '<input type="hidden" name="action" value="wicket_mship_totals_recalc_preview_csv">' ), $( '<input type="hidden" name="_wpnonce">' ).val( ajaxNonce ) );
    $( 'body' ).append( $f ); $f.trigger( 'submit' ); $f.remove();
  } );

  $( '#wicket-mship-totals-recalc-preview-button' ).on( 'click', function ( e ) {
    e.preventDefault();
    fields = $( form.elements ).serializeArray().filter( function ( f ) {
      return f.name.indexOf( 'wicket_mship_totals_recalc[' ) === 0 && f.name !== 'wicket_mship_totals_recalc[mode]';
    } );
    sortBy = 'id'; sortOrder = 'asc';
    $dialog.empty().append( $( '<p></p>' ).append( $( '<span class="spinner is-active"></span>' ), text( 'Finding matching subscriptions…' ) ) );
    $dialog.dialog( 'open' );
    load( 1 );
  } );
} );
