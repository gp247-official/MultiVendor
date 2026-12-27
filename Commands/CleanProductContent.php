<?php

namespace App\GP247\Plugins\MultiVendor\Commands;

use GP247\Core\Support\RichHtmlCleaner;
use GP247\Shop\Models\ShopProduct;
use GP247\Shop\Models\ShopProductDescription;
use Illuminate\Console\Command;

/**
 * Find product content that vendors saved before the plugin cleaned it on save, and clean it.
 *
 * What it does: reads the content of products owned by vendor stores (never the marketplace's
 * own store) and lists the ones holding something the vendor form no longer accepts, with the
 * parts that would go. Nothing is written without --execute.
 *
 * With --execute: only the listed rows change, and only their `content`. The previous content
 * is first written to storage/backups/multi-vendor/product-content-<time>.json (product id,
 * language, content), the one way back besides a database backup. Running again finds nothing.
 *
 * @aidlc-unit multi-vendor-pro
 * @aidlc-story US-multi-vendor-pro-vendor-html-content-safe
 * @aidlc-adr multi-vendor_vendor-html-content
 */
class CleanProductContent extends Command
{
    /** @var string */
    protected $signature = 'gp247:vendor-clean-content
        {--execute : Clean the listed content. Without it the command only lists}';

    /** @var string */
    protected $description = 'List the product content of vendors that holds code or other parts the vendor form refuses; --execute cleans it';

    /**
     * @param RichHtmlCleaner $cleaner
     * @return int
     */
    public function handle(RichHtmlCleaner $cleaner): int
    {
        $found = $this->findings($cleaner);
        if ($found === []) {
            $this->info('No vendor product content needs cleaning.');

            return self::SUCCESS;
        }

        $this->table(['Store', 'Product', 'SKU', 'Language', 'Would be removed'], array_map(
            fn (array $row) => [$row['store_id'], $row['product_id'], $row['sku'], $row['lang'], implode(', ', $row['removals'])],
            $found
        ));

        if (!$this->option('execute')) {
            $this->warn(count($found).' content(s) listed, nothing changed. Back up the database, then run again with --execute to clean them.');

            return self::SUCCESS;
        }

        $backup = $this->backup($found);
        foreach ($found as $row) {
            ShopProductDescription::where('product_id', $row['product_id'])->where('lang', $row['lang'])
                ->update(['content' => $cleaner->clean($row['content'])]);
        }
        $this->info(count($found).' content(s) cleaned. Previous content: '.$backup);

        return self::SUCCESS;
    }

    /**
     * @param RichHtmlCleaner $cleaner
     * @return array<int, array{store_id:string, product_id:string, sku:string, lang:string, content:string, removals:array<int, string>}>
     */
    private function findings(RichHtmlCleaner $cleaner): array
    {
        $found = [];
        ShopProduct::where('store_id', '<>', GP247_STORE_ID_ROOT)->select(['id', 'store_id', 'sku'])
            ->chunkById(200, function ($products) use ($cleaner, &$found): void {
                $products = $products->keyBy(fn ($product) => (string) $product->id);
                $rows = ShopProductDescription::whereIn('product_id', $products->keys()->all())
                    ->whereNotNull('content')->where('content', '<>', '')->get(['product_id', 'lang', 'content']);
                foreach ($rows as $row) {
                    $removals = $cleaner->removals((string) $row->content);
                    if ($removals === []) {
                        continue;
                    }
                    $product = $products[(string) $row->product_id];
                    $found[] = [
                        'store_id' => (string) $product->store_id, 'product_id' => (string) $product->id, 'sku' => (string) $product->sku,
                        'lang' => (string) $row->lang, 'content' => (string) $row->content, 'removals' => $removals,
                    ];
                }
            });

        return $found;
    }

    /**
     * Keep the content about to change.
     *
     * @param array<int, array<string, mixed>> $found
     * @return string File written.
     * @throws \RuntimeException When it cannot be written: nothing is changed then.
     */
    private function backup(array $found): string
    {
        $folder = storage_path('backups/multi-vendor');
        $file = $folder.'/product-content-'.now()->format('Ymd-His-u').'.json';
        $rows = array_map(fn (array $row) => array_intersect_key($row, ['product_id' => 1, 'lang' => 1, 'content' => 1]), $found);
        $json = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
        if ((!is_dir($folder) && !@mkdir($folder, 0755, true)) || $json === false || @file_put_contents($file, $json) === false) {
            throw new \RuntimeException('Cannot write '.$file.'; nothing was changed.');
        }

        return $file;
    }
}
