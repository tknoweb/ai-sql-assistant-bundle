<?php

namespace Tknoweb\AiSqlAssistantBundle\Tests\Unit\Manager;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;
use Symfony\UX\Chartjs\Builder\ChartBuilder;
use Symfony\UX\Chartjs\Model\Chart;
use Tknoweb\AiSqlAssistantBundle\Manager\ResultManager;
use Tknoweb\AiSqlAssistantBundle\Tests\Fixtures\StoreStatus;

/**
 * The shaping of a query result for the user: headers, labels of the coded columns, chart and Excel file.
 */
class ResultManagerTest extends TestCase
{
    private const PALETTE = ['#111111', '#222222'];

    public function testLabelsTheColumns(): void
    {
        $resultManager = $this->createResultManager();

        $this->assertSame('Status of the store', $resultManager->getColumnLabel('store_status'));
        $this->assertSame('Store count', $resultManager->getColumnLabel('store_count'));
        $this->assertSame('Total', $resultManager->getColumnLabel(' total_ '));
        $this->assertSame('Year', $resultManager->getColumnLabel('year'));
    }

    public function testLabelsTheCodesOfTheCodedColumns(): void
    {
        $rows = $this->createResultManager()->getLabelledRows(['columns' => ['name', 'store_status'], 'rows' => [
            ['name' => 'open', 'store_status' => 'open'],
            ['name' => 'Two', 'store_status' => 'open,closed'],
            ['name' => 'Three', 'store_status' => null],
        ]]);

        $this->assertSame([
            ['name' => 'open', 'store_status' => 'Open store'],
            ['name' => 'Two', 'store_status' => 'Open store, Closed store'],
            ['name' => 'Three', 'store_status' => null],
        ], $rows);

        // A column QueryManager found holding codes under an alias of the model, a code without any label staying as it is
        $rows = $this->createResultManager()->getLabelledRows(['columns' => ['name', 'state'], 'codedColumns' => ['state'], 'rows' => [
            ['name' => 'open', 'state' => 'closed'],
            ['name' => 'Two', 'state' => 'unknown'],
        ]]);

        $this->assertSame([['name' => 'open', 'state' => 'Closed store'], ['name' => 'Two', 'state' => 'unknown']], $rows);
    }

    public function testDrawsOneSeriesPerValueColumn(): void
    {
        $rows = [['year' => 2024, 'stores' => '3', 'employees' => 5], ['year' => 2025, 'stores' => 4, 'employees' => 'n/a']];

        $chart = $this->createResultManager()->createChart($rows, ['type' => 'line', 'labelColumn' => 'year', 'valueColumns' => ['stores', 'employees']]);

        $this->assertSame(Chart::TYPE_LINE, $chart->getType());
        $this->assertSame([
            'labels' => ['2024', '2025'],
            'datasets' => [
                ['label' => 'Stores', 'backgroundColor' => '#111111', 'borderColor' => '#111111', 'data' => [3.0, 4.0]],
                ['label' => 'Employees', 'backgroundColor' => '#222222', 'borderColor' => '#222222', 'data' => [5.0, null]],
            ],
        ], $chart->getData());
        // The options of the configuration come on top of the default ones
        $this->assertSame(['plugins' => ['legend' => ['position' => 'bottom'], 'datalabels' => ['display' => true]]], $chart->getOptions());
    }

    public function testColorsEachSliceOfAPieChart(): void
    {
        $rows = [['status' => 'Open', 'n' => 3], ['status' => 'Closed', 'n' => 1], ['status' => 'Merged', 'n' => 2]];

        $chart = $this->createResultManager()->createChart($rows, ['type' => 'pie', 'labelColumn' => 'status', 'valueColumns' => ['n', 'other']]);

        $this->assertSame(Chart::TYPE_PIE, $chart->getType());
        $this->assertCount(1, $chart->getData()['datasets'], 'A pie chart draws a single series.');
        $this->assertSame(['#111111', '#222222', '#0b0b0b'], $chart->getData()['datasets'][0]['backgroundColor']);
        $this->assertSame(Chart::TYPE_BAR, $this->createResultManager()->createChart($rows, ['type' => 'bar', 'labelColumn' => 'status', 'valueColumns' => ['n']])->getType());
    }

    public function testShadesThePaletteAtEachNewRound(): void
    {
        $rows = array_map(fn (int $n) => ['label' => 'Slice '.$n, 'n' => $n], range(1, 11));

        $colors = $this->createResultManager()->createChart($rows, ['type' => 'pie', 'labelColumn' => 'label', 'valueColumns' => ['n']])->getData()['datasets'][0]['backgroundColor'];

        // The palette, then darker (35% of black), lighter (35% of white), darker still (60%), lighter still (60%), then the palette again
        $this->assertSame([
            '#111111', '#222222',
            '#0b0b0b', '#161616',
            '#646464', '#6f6f6f',
            '#070707', '#0e0e0e',
            '#a0a0a0', '#a7a7a7',
            '#111111',
        ], $colors);

        // A short hexadecimal color is shaded as well, any other one repeated as it is
        $colors = $this->createResultManager(palette: ['#123', 'rebeccapurple'])
            ->createChart(array_slice($rows, 0, 4), ['type' => 'pie', 'labelColumn' => 'label', 'valueColumns' => ['n']])
            ->getData()['datasets'][0]['backgroundColor'];
        $this->assertSame(['#123', 'rebeccapurple', '#0b1621', 'rebeccapurple'], $colors);

        // So is each series of the other charts
        $series = $this->createResultManager(palette: ['#111111'])
            ->createChart($rows, ['type' => 'bar', 'labelColumn' => 'label', 'valueColumns' => ['n', 'n']])
            ->getData()['datasets'];
        $this->assertSame(['#111111', '#0b0b0b'], array_column($series, 'backgroundColor'));
    }

    public function testDrawsAPieWithTheProportionAndTheBordersOfChartJs(): void
    {
        $rows = [['status' => 'Open', 'n' => 3], ['status' => 'Closed', 'n' => 1]];

        $pie = $this->createResultManager()->createChart($rows, ['type' => 'pie', 'labelColumn' => 'status', 'valueColumns' => ['n']]);
        $bar = $this->createResultManager()->createChart($rows, ['type' => 'bar', 'labelColumn' => 'status', 'valueColumns' => ['n']]);

        // As wide as high by default in Chart.js, a pie gets the proportion of the other charts, which keep the default one
        $this->assertSame(2, $pie->getOptions()['aspectRatio']);
        $this->assertArrayNotHasKey('aspectRatio', $bar->getOptions());
        // Its slices keep the border of Chart.js rather than the color of the first one, a bar its own color
        $this->assertArrayNotHasKey('borderColor', $pie->getData()['datasets'][0]);
        $this->assertSame('#111111', $bar->getData()['datasets'][0]['borderColor']);

        // The options of the configuration still come on top
        $this->assertSame(1, $this->createResultManager(['aspectRatio' => 1])->createChart($rows, ['type' => 'pie', 'labelColumn' => 'status', 'valueColumns' => ['n']])->getOptions()['aspectRatio']);
    }

    public function testExportsAnExcelFileThatRunsNoFormula(): void
    {
        $response = $this->createResultManager()->createSpreadsheetResponse(
            ['name', 'store_status', 'n'],
            [['name' => '=HYPERLINK("http://evil.test","Click")', 'store_status' => 'Open store', 'n' => 3], ['name' => 'Plain', 'store_status' => null, 'n' => 4.5]],
            'Stores by status'
        );

        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));
        $this->assertSame(sprintf('attachment; filename=stores-by-status-%s.xlsx', date('Y-m-d')), $response->headers->get('Content-Disposition'));

        $worksheet = $this->readSpreadsheet($response)->getActiveSheet();
        $this->assertSame(['Name', 'Status of the store', 'N'], [$worksheet->getCell('A1')->getValue(), $worksheet->getCell('B1')->getValue(), $worksheet->getCell('C1')->getValue()]);
        $this->assertTrue($worksheet->getStyle('A1')->getFont()->getBold());
        $this->assertSame('=HYPERLINK("http://evil.test","Click")', $worksheet->getCell('A2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $worksheet->getCell('A2')->getDataType(), 'A text starting with "=" must stay a text.');
        $this->assertSame(4.5, $worksheet->getCell('C3')->getValue());
    }

    public function testNamesAnUntitledExportAfterItsDate(): void
    {
        $response = $this->createResultManager()->createSpreadsheetResponse([], [], '  ');

        $this->assertSame(sprintf('attachment; filename=export-%s.xlsx', date('Y-m-d')), $response->headers->get('Content-Disposition'));
    }

    private function readSpreadsheet(StreamedResponse $response): Spreadsheet
    {
        ob_start();
        $response->sendContent();
        $file = tempnam(sys_get_temp_dir(), 'ai_sql_assistant_test_');
        file_put_contents($file, ob_get_clean());

        try {
            return (new Xlsx())->load($file);
        } finally {
            unlink($file);
        }
    }

    private function createResultManager(array $chartOptions = ['plugins' => ['datalabels' => ['display' => true]]], array $palette = self::PALETTE): ResultManager
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['open' => 'Open store', 'closed' => 'Closed store', 'columnStoreStatus' => 'Status of the store'], 'en', 'messages');

        return new ResultManager(
            $translator,
            new ChartBuilder(),
            new AsciiSlugger(),
            ['store_status' => StoreStatus::class],
            'messages',
            'column',
            $palette,
            $chartOptions,
        );
    }
}
