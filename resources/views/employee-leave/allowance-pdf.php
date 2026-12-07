<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>
@page { size: A4 landscape; margin: 24px; }
body { font: 8px "DejaVu Sans", sans-serif; } table { width: 100%; border-collapse: collapse; }
th, td { border: 1px solid #aab3c0; padding: 3px; overflow-wrap: break-word; } th { background: #091530; color: white; }
</style></head><body>
<h1><?= e($title) ?></h1><p><?= e($period) ?></p>
<table><thead><tr><?php foreach ($headers as $heading): ?><th><?= e($heading) ?></th><?php endforeach; ?></tr></thead>
<tbody><?php foreach ($records as $row): ?><tr><?php foreach ($row as $value): ?><td><?= e((string)$value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table>
<h2>Totals</h2><dl><?php foreach ($summary as [$label,$value]): ?><dt><?= e($label) ?></dt><dd><?= e((string)$value) ?></dd><?php endforeach; ?></dl>
</body></html>
