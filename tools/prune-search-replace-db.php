<?php
/**
 * Keep only the Search Replace DB runtime files required by MXP Dev Tools.
 *
 * The upstream package includes a standalone web UI and CLI. They are not part
 * of this plugin's integration surface and must not be shipped below a public
 * WordPress plugin directory.
 */

$root = dirname(__DIR__);
$package_dir = $root . '/vendor/interconnectit/search-replace-db';
$keep = array(
	'LICENSE.txt' => true,
	'composer.json' => true,
	'srdb.class.php' => true,
);

if (!is_dir($package_dir)) {
	fwrite(STDERR, "Search Replace DB package is missing.\n");
	exit(1);
}

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator($package_dir, FilesystemIterator::SKIP_DOTS),
	RecursiveIteratorIterator::CHILD_FIRST
);

foreach ($iterator as $item) {
	$path = $item->getPathname();
	$relative = substr($path, strlen($package_dir) + 1);
	if ($item->isDir() && !$item->isLink()) {
		if (count(scandir($path)) === 2) {
			rmdir($path);
		}
		continue;
	}
	if (!isset($keep[$relative])) {
		unlink($path);
	}
}

$bin = $root . '/vendor/bin/srdb.cli.php';
if (is_link($bin) || is_file($bin)) {
	unlink($bin);
}
$bin_dir = dirname($bin);
if (is_dir($bin_dir) && count(scandir($bin_dir)) === 2) {
	rmdir($bin_dir);
}
