<?php
// Admin section switch. Set $tab = 'clients' | 'projects' before including.
?>
<nav class="seg" aria-label="Admin sections">
  <a href="/admin/clients"<?= $tab === 'clients' ? ' aria-current="page"' : '' ?>>Clients</a>
  <a href="/admin/projects"<?= $tab === 'projects' ? ' aria-current="page"' : '' ?>>Projects</a>
</nav>
