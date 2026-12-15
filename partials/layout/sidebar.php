    <?php
    // One place to define navigation: [id, label, icon-path]
    $nav = [
      ['dashboard',    'Dashboard',          'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
      ['inventory',    'Inventory',          'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4'],
      ['transactions', 'Transactions',       'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01'],
    ];
    $manage = [
      ['locations',    'Locations & Suppliers', 'M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z M15 11a3 3 0 11-6 0 3 3 0 016 0z'],
      ['users',        'Users',                 'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z'],
      ['email-config', 'Email alerts',          'M3 8l9 6 9-6M5 6h14a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2z'],
      ['logs',         'Activity log',          'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
    ];
    $link = function ($item, $active) {
      [$id, $label, $d] = $item;
      $cls = $active ? 'bg-blue-50 text-blue-700 font-semibold' : 'text-slate-600';
      echo '<button id="nav-' . $id . '" class="nav-link w-full flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors ' . $cls . '">'
         . '<svg class="w-[18px] h-[18px] shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.75"><path stroke-linecap="round" stroke-linejoin="round" d="' . $d . '"></path></svg>'
         . $label . '</button>';
    };
    ?>
    <aside id="sidebar" class="fixed top-14 bottom-0 left-0 z-30 w-64 bg-white border-r border-slate-200 transform -translate-x-full lg:translate-x-0 transition-transform duration-200 ease-in-out flex flex-col justify-between overflow-y-auto">
      <nav class="p-3 space-y-0.5" aria-label="Main">
        <div class="nav-group">Actions</div>
        <button type="button" class="nav-action" data-quick="quick-btn-receive"><span class="dot"></span>Receive delivery</button>
        <button type="button" class="nav-action" data-quick="quick-btn-release"><span class="dot"></span>Issue stock</button>
        <button type="button" class="nav-action is-danger" data-quick="quick-btn-defective"><span class="dot"></span>Return defective</button>

        <div class="nav-group">Overview</div>
        <?php foreach ($nav as $i => $item) { $link($item, $i === 0); } ?>

        <div class="nav-group">Manage</div>
        <?php foreach ($manage as $item) { $link($item, false); } ?>
      </nav>

      <div class="p-3 border-t border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5 min-w-0 px-2 py-1.5">
          <div class="w-8 h-8 rounded-full bg-blue-100 text-blue-700 flex items-center justify-center text-xs font-semibold shrink-0" id="sidebar-user-avatar">—</div>
          <div class="min-w-0">
            <div id="sidebar-user-name" class="text-sm font-medium text-slate-900 truncate">Loading…</div>
            <div id="sidebar-user-email" class="text-[11px] text-slate-500 truncate"></div>
          </div>
        </div>
      </div>
    </aside>
