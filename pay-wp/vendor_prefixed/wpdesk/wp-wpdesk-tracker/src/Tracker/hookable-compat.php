<?php

namespace WPPayVendor\WPDesk\Tracker;

if (interface_exists(\WPPayVendor\WPDesk\PluginBuilder\Plugin\Hookable::class) && interface_exists(\WPPayVendor\WPDesk\PluginBuilder\Plugin\HookableCollection::class)) {
    class_alias(\WPPayVendor\WPDesk\PluginBuilder\Plugin\Hookable::class, Hookable::class);
    class_alias(\WPPayVendor\WPDesk\PluginBuilder\Plugin\HookableCollection::class, HookableCollection::class);
} else {
    require_once __DIR__ . '/Hookable.php';
    require_once __DIR__ . '/HookableCollection.php';
}
