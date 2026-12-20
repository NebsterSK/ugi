<?php

namespace App\Actions;

use App\Models\Entry;
use App\Models\Filter;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class SniffFilter
{
    protected const string SELECTOR_ENTRY = 'div.MuiGrid-root.MuiGrid-direction-xs-row.MuiGrid-grid-xs-12.MuiGrid-grid-md-8';

    protected const string SELECTOR_ENTRY_URL = 'a.MuiBox-root';

    protected const string SELECTOR_TITLE = 'h2.MuiTypography-root';

    protected const string SELECTOR_ADDRESS = 'p.MuiTypography-root.MuiTypography-body3.MuiTypography-noWrap';

    protected const string SELECTOR_ROOMS = 'p.MuiTypography-root.MuiTypography-body3.MuiTypography-noWrap';

    protected const string SELECTOR_AREA = 'p.MuiTypography-root.MuiTypography-body3';

    protected const string SELECTOR_PRICE = 'a.MuiStack-root > p.MuiTypography-root.MuiTypography-h5';

    protected const string SELECTOR_PRICE_PER_SQM = 'a.MuiStack-root > p.MuiTypography-root.MuiTypography-label1';

    protected const string SELECTOR_CANONICAL = 'link[rel="canonical"]';

    protected const int DUPLICATE_TITLE_SIMILARITY = 90;

    protected const int DUPLICATE_AREA_TOLERANCE = 2;

    protected ?OutputInterface $output = null;

    /**
     * @var array{saved: int, skipped: int, failed: int}
     */
    protected array $counts = ['saved' => 0, 'skipped' => 0, 'failed' => 0];

    /**
     * Create or update entries from every results page of the given filter, reporting progress to the given console output.
     *
     * @return array{saved: int, skipped: int, failed: int} Listings saved, skipped as duplicates and failed to parse or save.
     *
     * @throws RequestException When the first results page cannot be loaded.
     */
    public function handle(Filter $filter, ?OutputInterface $output = null): array
    {
        $this->output = $output;
        $this->counts = ['saved' => 0, 'skipped' => 0, 'failed' => 0];

        $this->write('<info>Sniffing filter: '.$filter->name.'</info>');

        $page = 1;

        while (true) {
            $url = $filter->url($page);

            $this->write('<info>Requesting: '.$url.'</info>');

            $response = Http::withoutRedirecting()->get($url);

            if ($response->redirect()) {
                $this->rejectResultsPage($filter, $url, 'redirected to '.$response->header('Location'));
                break;
            }

            if ($page === 1) {
                $response->throw();
            } elseif (! $response->ok()) {
                $this->write('<info>Page '.$page.' returned HTTP '.$response->status().', stopping.</info>');
                break;
            }

            $crawler = new Crawler($response->body());

            $entries = $crawler->filter(self::SELECTOR_ENTRY);

            if ($entries->count() === 0) {
                $this->write('<info>No entries found on page '.$page.', stopping.</info>');
                break;
            }

            $canonicalUrl = $this->canonicalUrl($crawler);

            if ($canonicalUrl !== null && $canonicalUrl !== $url) {
                $this->rejectResultsPage($filter, $url, 'canonical URL is '.$canonicalUrl);
                break;
            }

            $entries->each(fn (Crawler $node) => $this->saveEntry($node));

            $page++;

            Sleep::for(rand(1, 3))->seconds();
        }

        return $this->counts;
    }

    protected function saveEntry(Crawler $node): void
    {
        $this->write('Processing entry...');

        try {
            $entryUrl = $node->filter(self::SELECTOR_ENTRY_URL)->first()->attr('href');

            if ($entryUrl === null) {
                throw new InvalidArgumentException('The entry link has no href.');
            }

            $internalId = Str::of($entryUrl)->after('https://www.nehnutelnosti.sk/detail/')->before('/')->toString();

            $title = $node->filter(self::SELECTOR_TITLE)->first()->text();

            $wholeAddress = $node->filter(self::SELECTOR_ADDRESS)->first()->text();
            $street = Str::of($wholeAddress)->before(',');
            $district = Str::of($wholeAddress)->after(', Bratislava-')->before(',')->replace('Bratislava-', '');

            $roomsText = $node->filter(self::SELECTOR_ROOMS)->slice(1)->text();
            $rooms = Str::of($roomsText)->before(' ')->toInteger();

            $areaText = $node->filter(self::SELECTOR_AREA)->slice(2)->text();
            $area = Str::of($areaText)->before(' m')->toInteger();

            $priceText = $node->filter(self::SELECTOR_PRICE)->first()->text();
            $price = Str::of($priceText)->before(' €')->replace("\u{A0}", '')->toInteger();

            $pricePerSqmText = $node->filter(self::SELECTOR_PRICE_PER_SQM)->first()->text();
            $pricePerSqm = Str::of($pricePerSqmText)->before(' €')->replace("\u{A0}", '')->toInteger();
        } catch (InvalidArgumentException $e) {
            Log::warning('Entry could not be parsed, the listing markup has probably changed', [
                'exception_message' => $e->getMessage(),
                'html' => Str::limit($node->outerHtml(), 2000),
            ]);

            $this->write('<error>Entry could not be parsed: '.$e->getMessage().'</error>');

            $this->counts['failed']++;

            return;
        }

        if (! Entry::query()->where('internal_id', $internalId)->exists()) {
            $duplicate = $this->findDuplicate($title, $rooms, $area);

            if ($duplicate) {
                $this->write('<comment>Skipping duplicate of entry #'.$duplicate->id.': '.$title.'</comment>');

                $this->counts['skipped']++;

                return;
            }
        }

        try {
            Entry::upsert([
                'internal_id' => $internalId,
                'url' => $entryUrl,
                'title' => $title,
                'rooms' => $rooms,
                'street' => $street,
                'district' => $district,
                'area' => $area,
                'price' => $price,
                'price_per_sqm' => $pricePerSqm,
            ], [
                'internal_id',
            ], [
                'title',
                'rooms',
                'street',
                'district',
                'area',
                'price',
                'price_per_sqm',
            ]);
        } catch (Throwable $e) {
            Log::error('Entry was not created or updated', [
                'exception_message' => $e->getMessage(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'internal_id' => $internalId,
                'title' => $title,
            ]);

            $this->write('<error>Entry was not created or updated: '.$title.'</error>');

            $this->counts['failed']++;

            return;
        }

        $this->counts['saved']++;

        $this->write('Entry created or updated: '.$title);
    }

    /**
     * Canonical URL of the results page, null when the page does not declare one.
     */
    protected function canonicalUrl(Crawler $crawler): ?string
    {
        $canonicalLink = $crawler->filter(self::SELECTOR_CANONICAL);

        return $canonicalLink->count() > 0 ? $canonicalLink->attr('href') : null;
    }

    /**
     * Count a results page that is not the requested one as failed, so its listings (e.g. the unfiltered
     * results the site falls back to when it does not recognise a parameter) are not saved.
     */
    protected function rejectResultsPage(Filter $filter, string $url, string $reason): void
    {
        Log::warning('Results page does not match the filter, its parameters were probably not applied', [
            'filter_id' => $filter->id,
            'url' => $url,
            'reason' => $reason,
        ]);

        $this->write('<error>Results page does not match the filter ('.$reason.'), stopping.</error>');

        $this->counts['failed']++;
    }

    /**
     * Existing entry with the same number of rooms, almost the same area and a title at least 90 % similar to the given one.
     */
    protected function findDuplicate(string $title, int $rooms, int $area): ?Entry
    {
        $normalizedTitle = $this->normalizeTitle($title);

        return Entry::query()
            ->where('rooms', $rooms)
            ->whereBetween('area', [$area - self::DUPLICATE_AREA_TOLERANCE, $area + self::DUPLICATE_AREA_TOLERANCE])
            ->get(['id', 'title'])
            ->first(function (Entry $entry) use ($normalizedTitle): bool {
                similar_text($normalizedTitle, $this->normalizeTitle($entry->title), $similarity);

                return $similarity >= self::DUPLICATE_TITLE_SIMILARITY;
            });
    }

    protected function normalizeTitle(string $title): string
    {
        return Str::of($title)->ascii()->squish()->lower()->toString();
    }

    protected function write(string $message): void
    {
        $this->output?->writeln($message);
    }
}
