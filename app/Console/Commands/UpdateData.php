<?php

namespace App\Console\Commands;

//use App\Services\DataUpdateService;
use Illuminate\Console\Command;
use App\Services\WpService;
use App\Services\CacheService;
use Illuminate\Support\Facades\Redis;


class UpdateData extends Command
{
    private const SYNCED_KEY = 'update-data:last-modified';
    private const RECORD_VERSION_KEY = 'update-data:record-version';

    private array $recordVersions = [];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'update-data';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetches data from WP and saves it to cache';

    private string $bucket;


    /**
     * Execute the console command.
     *
     * @return void
     */
    public function handle()
    {

        $this->cacheService = new CacheService();

        $lastModified = (new WpService('current'))->get('last-modified', 'v3');

        if ($lastModified && $lastModified === Redis::get(self::SYNCED_KEY)) {
            $this->info("Nothing changed since the last update");
            return;
        }

        $this->info("Data update started");
        $this->newLine();

        $this->recordVersions = json_decode((new WpService('current'))->get('record-versions', 'v3'), true) ?: [];

        foreach (array_keys(WpService::BUCKET_HEADERS) as $bucket) {

            $this->bucket = $bucket;
            // Fresh instance per bucket so the memoised lists do not leak across app versions.
            $this->wpService = new WpService($bucket);

            $this->newLine();
            $this->info("bucket: {$bucket}");

            $this->updateLists('v3');
            $this->updateSingleRecords('v3');
            $this->updateCategories('v3');
            $this->updatePages('v3');

        }

        // Stores the value read before the sweep, so an edit made during it triggers the next run.
        // Expires so data a failed request left stale is refetched within a day.
        Redis::set(self::SYNCED_KEY, $lastModified, 'EX', 86400);

        $this->newLine();
        $this->info("Data update finished");

    }

    private function updateLists($version): void
    {

        $this->info("fetching lists");

        $lists = $this->wpService->getLists($version);

        foreach ($lists as $list => $data) {

            $this->newLine();
            $this->info($this->cacheService->set($version . '/' . $list . ':' . $this->bucket, $data));

        }

    }

    private function updateSingleRecords($version): void
    {

        $this->newLine();
        $this->info("fetching single records");

        $singleRecordsIDs = $this->wpService->getSingleRecordsIDs();

        foreach ($singleRecordsIDs as $type => $IDs) {

            foreach ($IDs as $ID) {

                $key = "{$version}/{$type}:{$ID}:{$this->bucket}";
                $versionKey = self::RECORD_VERSION_KEY . ":{$key}";
                $recordVersion = $this->recordVersions[$type][$ID] ?? null;

                if ($recordVersion && $recordVersion === Redis::get($versionKey) && $this->cacheService->exists($key)) {
                    continue;
                }

                $record = $this->wpService->get("${version}/{$type}/{$ID}");

                $this->newLine();
                $this->info($this->cacheService->set($key, $record));

                if ($record && $recordVersion) {
                    Redis::set($versionKey, $recordVersion);
                }

            }

        }

    }

    private
    function updateCategories($version): void
    {
        $this->newLine();
        $this->info("fetching categories");

        $categories = $this->wpService->getCategories($version);

        foreach ($categories as $category => $data) {

            $this->newLine();
            $this->info($this->cacheService->set($version . '/' . $category . ':' . $this->bucket, $data));

        }

    }

    private
    function updatePages($version): void
    {
        $this->newLine();
        $this->info("fetching pages");

        $pages = $this->wpService->getPages($version);

        foreach ($pages as $page => $data) {

            $this->newLine();
            $this->info($this->cacheService->set($version . '/' . $page . ':' . $this->bucket, $data));

        }

    }


}
