<?php
namespace Durabl\Plugin\Migration;

defined( 'ABSPATH' ) || exit;

interface MigrationInterface {
	public static function up(): void;
	public static function down(): void;
}
