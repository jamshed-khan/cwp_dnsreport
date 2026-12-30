<div id="dnsreport">
  <header class="dr-top">
    <div class="dr-hero">
      <div class="dr-head">
        <div>
          <h1><?php echo $t('TITLE'); ?></h1>
          <p><?php echo $t('LEAD'); ?></p>
        </div>
        <button type="button" class="dr-update" id="dr-update" hidden>
          <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11m0 0 4.5-4.5M12 15l-4.5-4.5M5 20h14"/></svg>
          <span><b id="dr-utext"><?php echo $t('UPDATE'); ?></b><small id="dr-uver"></small></span>
        </button>
      </div>
      <nav class="dr-tabs" role="tablist">
        <button type="button" role="tab" data-tab="check"><?php echo $t('TAB_CHECK'); ?></button>
        <button type="button" role="tab" data-tab="reports"><?php echo $t('TAB_REPORTS'); ?></button>
        <button type="button" role="tab" data-tab="settings"><?php echo $t('TAB_SETTINGS'); ?></button>
      </nav>
    </div>
  </header>

  <div class="dr-msg" id="dr-msg" role="status" hidden></div>

  <section data-view="check" hidden>
    <div class="dr-card dr-connect" id="dr-connect" hidden>
      <div>
        <h2><?php echo $t('CONNECT_T'); ?></h2>
        <p><?php echo $t('CONNECT_D'); ?></p>
      </div>
      <button type="button" class="dr-btn dr-pri" data-go="settings"><?php echo $t('OPEN_SETTINGS'); ?></button>
    </div>
    <form class="dr-card" id="dr-form">
      <h2><?php echo $t('WHAT'); ?></h2>
      <div class="dr-choices">
        <label><input type="checkbox" name="types[]" value="main" checked><span><b><?php echo $t('MAIN'); ?></b><small><?php echo $t('MAIN_D'); ?></small></span></label>
        <label><input type="checkbox" name="types[]" value="addon" checked><span><b><?php echo $t('ADDON'); ?></b><small><?php echo $t('ADDON_D'); ?></small></span></label>
        <label><input type="checkbox" name="types[]" value="subdomain"><span><b><?php echo $t('SUB'); ?></b><small><?php echo $t('SUB_D'); ?></small></span></label>
      </div>
      <label class="dr-opt"><input type="checkbox" name="expiry" value="1" checked><span><b><?php echo $t('EXPIRY'); ?></b><small><?php echo $t('EXPIRY_D'); ?></small></span></label>
      <button type="submit" class="dr-btn dr-pri" id="dr-run"><?php echo $t('RUN'); ?></button>
      <div class="dr-progress" id="dr-progress" hidden>
        <div class="dr-bar"><i id="dr-fill"></i></div>
        <span id="dr-ptext" aria-live="polite"></span>
        <button type="button" class="dr-btn dr-line" id="dr-cancel"><?php echo $t('CANCEL'); ?></button>
      </div>
    </form>
    <div class="dr-headrow">
      <h2><?php echo $t('RECENT'); ?></h2>
      <button type="button" class="dr-link" data-go="reports"><?php echo $t('ALL_REPORTS'); ?></button>
    </div>
    <div class="dr-card dr-flush"><div class="dr-list" id="dr-recent"></div></div>
  </section>

  <section data-view="reports" hidden>
    <div class="dr-card dr-flush"><div class="dr-list" id="dr-all"></div></div>
  </section>

  <section data-view="report" hidden>
    <button type="button" class="dr-link" data-go="reports">&lsaquo; <?php echo $t('BACK'); ?></button>
    <div class="dr-headrow">
      <h2 id="dr-rtitle"></h2>
      <button type="button" class="dr-btn dr-line" id="dr-csv"><?php echo $t('CSV'); ?></button>
    </div>
    <div class="dr-filters" id="dr-filters"></div>
    <div class="dr-card dr-flush">
      <div class="dr-search"><input type="search" id="dr-q" placeholder="<?php echo $t('SEARCH'); ?>" aria-label="<?php echo $t('SEARCH'); ?>"></div>
      <div class="dr-scroll">
        <table>
          <thead><tr><th>Status</th><th>Domain</th><th>Account</th><th>Account IP</th><th>Resolves to</th><th>Nameservers and mail</th></tr></thead>
          <tbody id="dr-rows"></tbody>
        </table>
      </div>
      <div class="dr-more"><button type="button" class="dr-btn dr-line" id="dr-more" hidden><?php echo $t('MORE'); ?></button></div>
    </div>
  </section>

  <section data-view="settings" hidden>
    <form id="dr-settings" autocomplete="off">
      <div class="dr-card">
        <h2><?php echo $t('API_T'); ?></h2>
        <p><?php echo $t('API_D'); ?></p>
        <div class="dr-grid">
          <label class="dr-f"><span><?php echo $t('HOST'); ?></span><input name="host" required></label>
          <label class="dr-f dr-short"><span><?php echo $t('PORT'); ?></span><input name="port" type="number" min="1" max="65535" required></label>
        </div>
        <label class="dr-f"><span><?php echo $t('TOKEN'); ?></span><input name="token" type="password" autocomplete="new-password" spellcheck="false"></label>
      </div>
      <div class="dr-card">
        <h2><?php echo $t('DNS_T'); ?></h2>
        <label class="dr-f"><span><?php echo $t('RESOLVERS'); ?></span><input name="resolvers" required><small><?php echo $t('RESOLVERS_D'); ?></small></label>
        <label class="dr-f"><span><?php echo $t('EXTRA'); ?></span><input name="extra_ips"><small><?php echo $t('EXTRA_D'); ?></small></label>
      </div>
      <div class="dr-actions">
        <button type="submit" class="dr-btn dr-pri"><?php echo $t('SAVE'); ?></button>
        <button type="button" class="dr-btn dr-line" id="dr-test"><?php echo $t('TEST'); ?></button>
      </div>
    </form>
  </section>

  <footer class="dr-foot">
    <div class="dr-about">
      <a class="dr-logo" href="https://hostinpk.com/" target="_blank" rel="noopener" title="HostinPK">
        <img src="data:image/webp;base64,<?php echo preg_replace('/\s+/', '', file_get_contents(__DIR__ . '/assets/logo.b64')); ?>" width="268" height="100" alt="HostinPK">
      </a>
      <p>Web hosting, domains and VPS servers for small and medium-sized businesses since 2009, with free migration and 24/7 support.</p>
    </div>
<?php
$dnsreportLinks = [
    'Hosting on CWP' => [
        'cwp-shared-hosting' => 'Shared hosting',
        'cwp-wordpress-hosting' => 'WordPress hosting',
        'cwp-reseller-hosting' => 'Reseller hosting',
    ],
    'Servers and domains' => [
        'managed-vps-hosting' => 'Managed VPS',
        'unmanaged-vps-hosting' => 'Unmanaged VPS',
        'domains-pricing' => 'Domain pricing',
    ],
    'HostinPK' => [
        'about-us' => 'About us',
        'special-offers' => 'Special offers',
        'contact-us' => 'Contact us',
    ],
];
foreach ($dnsreportLinks as $heading => $links) {
    echo '    <nav aria-label="' . $heading . '"><h3>' . $heading . '</h3><ul>';
    foreach ($links as $slug => $label) {
        echo '<li><a href="https://hostinpk.com/' . $slug . '/" target="_blank" rel="noopener">' . $label . '</a></li>';
    }
    echo "</ul></nav>\n";
}
?>
    <div class="dr-ver">DNS Report <?php echo htmlspecialchars(\CwpDnsReport\Config::VERSION); ?> &middot; <button type="button" class="dr-link" id="dr-ucheck"><?php echo $t('UPDATE_CHECK'); ?></button></div>
  </footer>
</div>
