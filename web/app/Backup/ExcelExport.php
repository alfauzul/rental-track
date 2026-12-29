<?php

namespace App\Backup;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Writer;
use PDO;
use RuntimeException;
use ZipArchive;

/**
 * The records as Excel files that can be read without the app, one file per part of the business. HR is a file of its own, so the
 * others can be passed on without it. Deleted records and passwords are left out (the database backup has every record).
 *
 * A column name starting with ~ holds a code (payment_overdue -> Payment overdue), with ! a yes/no, with @ a list of staff ids.
 */
class ExcelExport
{
    /** Excel takes no longer text in one cell. */
    private const MAX_TEXT = 32767;

    /** @var array<int, string> staff id => name */
    private array $staff;

    /** @var array<string, Style> */
    private array $styles;

    private function __construct(private PDO $db)
    {
        $this->staff = $db->query('SELECT id, name FROM staff')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->styles = [
            'head' => (new Style)->setFontBold()->setBackgroundColor('DCE6F5'),
            'date' => (new Style)->setFormat('dd/mm/yyyy'),
            'stamp' => (new Style)->setFormat('dd/mm/yyyy hh:mm'),
            'money' => (new Style)->setFormat('#,##0.00'),
        ];
    }

    /** Makes every file in $dir. @return array<string, string> name of the file => its path */
    public static function write(PDO $db, string $dir, string $day): array
    {
        $export = new self($db);
        $files = [];
        foreach (self::books() as $book => $sheets) {
            $path = $dir.'/'.md5($book).'.xlsx';
            $export->book($path, $sheets);
            $files["$book $day.xlsx"] = $path;
        }

        return $files;
    }

    /** @param array<string, string> $sheets sheet name => query */
    private function book(string $path, array $sheets): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;
        foreach ($sheets as $name => $sql) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $first = false;
            $sheet->setName($name);
            $this->sheet($writer, $sql);
        }
        $writer->close();
        self::freezeHeadings($path, count($sheets));
    }

    /**
     * Keeps the headings in view while scrolling. OpenSpout can do this too, but writes an attribute that is not in the file
     * format ("showZeroes"), which Excel may report as damage. Sheets are copied in pieces, as they can be large.
     */
    private static function freezeHeadings(string $path, int $sheets): void
    {
        $pane = '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('An Excel file could not be written. The server may be out of disk space.');
        }
        $temp = [];
        for ($i = 1; $i <= $sheets; $i++) {
            $name = "xl/worksheets/sheet$i.xml";
            $in = $zip->getStream($name);
            $temp[] = $copy = "$path.$i";
            $out = fopen($copy, 'wb');
            fwrite($out, preg_replace('~<dimension [^>]*/>~', '$0'.$pane, stream_get_contents($in, 4096), 1));
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $zip->addFile($copy, $name);
        }
        $book = 'xl/workbook.xml';
        $zip->addFromString($book, preg_replace('~<sheets>~', '<bookViews><workbookView/></bookViews>$0', $zip->getFromName($book), 1));
        $saved = $zip->close();
        array_map('unlink', $temp);
        if (! $saved) {
            throw new RuntimeException('An Excel file could not be written. The server may be out of disk space.');
        }
    }

    private function sheet(Writer $writer, string $sql): void
    {
        $rows = $this->db->query($sql);
        $sheet = $writer->getCurrentSheet();
        $heads = $kinds = [];
        for ($i = 0; $i < $rows->columnCount(); $i++) {
            $meta = $rows->getColumnMeta($i);
            $mark = $meta['name'][0];
            $heads[$i] = ltrim($meta['name'], '~!@');
            $kinds[$i] = match (true) {
                $mark === '~' => 'code', $mark === '!' => 'yesno', $mark === '@' => 'staff',
                in_array($heads[$i], ['Job no.', 'Replaces job no.'], true) => 'RJ',
                in_array($heads[$i], ['Call no.', 'Service call no.'], true) => 'SC',
                default => match ($meta['native_type'] ?? '') {
                    'DATE' => 'date', 'DATETIME', 'TIMESTAMP' => 'stamp',
                    'NEWDECIMAL', 'DECIMAL' => str_contains($heads[$i], 'RM') ? 'money' : 'number',
                    'TINY', 'SHORT', 'LONG', 'LONGLONG', 'INT24', 'FLOAT', 'DOUBLE', 'YEAR' => 'number',
                    default => 'text',
                },
            };
            $sheet->setColumnWidth(match ($kinds[$i]) {
                'date', 'number', 'yesno', 'money', 'RJ', 'SC' => 13, 'stamp', 'code' => 17, default => 24,
            }, $i + 1);
        }
        $writer->addRow(Row::fromValues($heads, $this->styles['head']));
        $count = 1;
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            $writer->addRow(new Row(array_map(fn ($v, $kind) => $this->cell($v, $kind), $row, $kinds)));
            $count++;
        }
        $sheet->setAutoFilter(new AutoFilter(0, 1, count($heads) - 1, $count));
    }

    private function cell(?string $v, string $kind): Cell
    {
        if ($v === null || $v === '') {
            return new Cell\EmptyCell(null, null);
        }

        return match ($kind) {
            'number' => new Cell\NumericCell($v + 0, null),
            'money' => new Cell\NumericCell((float) $v, $this->styles['money']),
            // Dates that Excel cannot hold (before 1900, or 0000-00-00) stay as text.
            'date', 'stamp' => $v >= '1901' ? new Cell\DateTimeCell(new DateTimeImmutable($v), $this->styles[$kind]) : self::text($v),
            'RJ', 'SC' => self::text($kind.'-'.str_pad($v, 5, '0', STR_PAD_LEFT)), // as the app shows them
            'yesno' => self::text($v ? 'Yes' : 'No'),
            'code' => self::text(ucfirst(str_replace('_', ' ', $v))),
            'staff' => self::text(implode(', ', array_map(fn ($id) => $this->staff[$id] ?? "#$id", json_decode($v, true) ?: []))),
            default => self::text($v),
        };
    }

    /** Always as text: what someone typed must never run as an Excel formula. */
    private static function text(string $v): Cell
    {
        return new Cell\StringCell(mb_strlen($v) > self::MAX_TEXT ? mb_substr($v, 0, self::MAX_TEXT) : $v, null);
    }

    /** @return array<string, array<string, string>> file => sheet => query */
    private static function books(): array
    {
        return [
            'Rental' => [
                'Rental jobs' => 'SELECT j.id AS `Job no.`, m.unit_id AS `Machine`, m.model AS `Model`, m.ownership AS `~Ownership`, c.name AS `Client`,
                    j.sales_pic AS `Sales PIC`, j.status AS `~Status`, j.start_date AS `Start date`, j.end_date AS `End date`,
                    j.mob_date AS `MOB date`, (SELECT MAX(v.done_at) FROM movements v WHERE v.job_id = j.id AND v.kind = \'mob\' AND v.status = \'done\' AND v.deleted_at IS NULL) AS `MOB done`,
                    j.demob_date AS `DEMOB date`, (SELECT MAX(v.done_at) FROM movements v WHERE v.job_id = j.id AND v.kind = \'demob\' AND v.status = \'done\' AND v.deleted_at IS NULL) AS `DEMOB done`,
                    j.rental_type AS `~Rental type`, j.rate AS `Rate (RM)`, j.payment_term_days AS `Payment term (days)`,
                    j.transport AS `~Transport`, j.transport_charge AS `Transport charge (RM)`, j.site_name AS `Site`, j.site_address AS `Site address`,
                    j.city AS `City`, j.state AS `State`, j.site_map_url AS `Map link`, j.site_pic_name AS `Site PIC`, j.site_pic_phone AS `Site PIC phone`,
                    j.remarks AS `Remarks`, j.mmhe AS `!MMHE`, j.mmhe_project AS `MMHE project`, j.replaced_job_id AS `Replaces job no.`,
                    j.created_by AS `Created by`, j.created_at AS `Created`, j.updated_by AS `Updated by`, j.updated_at AS `Updated`
                    FROM rental_jobs j LEFT JOIN machines m ON m.id = j.machine_id LEFT JOIN clients c ON c.id = j.client_id
                    WHERE j.deleted_at IS NULL ORDER BY j.start_date DESC, j.id DESC',
                'MOB and DEMOB' => 'SELECT v.job_id AS `Job no.`, m.unit_id AS `Machine`, c.name AS `Client`, v.kind AS `~Type`, v.status AS `~Status`, v.planned_date AS `Planned date`,
                    v.done_at AS `Done`, v.done_by AS `Done by`, v.transport AS `~Transport`, COALESCE(d.name, v.driver_name) AS `Driver`, COALESCE(h.plate_no, v.vehicle_no) AS `Vehicle`,
                    v.pickup_time AS `Pickup time`, v.from_location AS `From`, v.to_location AS `To`, v.hourmeter AS `Hourmeter`
                    FROM movements v LEFT JOIN rental_jobs j ON j.id = v.job_id LEFT JOIN clients c ON c.id = j.client_id LEFT JOIN machines m ON m.id = COALESCE(v.machine_id, j.machine_id)
                    LEFT JOIN drivers d ON d.id = v.driver_id LEFT JOIN vehicles h ON h.id = v.vehicle_id
                    WHERE v.deleted_at IS NULL AND j.deleted_at IS NULL ORDER BY COALESCE(DATE(v.done_at), v.planned_date) DESC, v.id DESC',
                'Job remarks' => 'SELECT r.job_id AS `Job no.`, m.unit_id AS `Machine`, r.author AS `By`, r.created_at AS `Date`, r.body AS `Remark`
                    FROM job_remarks r JOIN rental_jobs j ON j.id = r.job_id LEFT JOIN machines m ON m.id = j.machine_id
                    WHERE r.deleted_at IS NULL AND j.deleted_at IS NULL ORDER BY r.created_at DESC, r.id DESC',
                'MMHE procedure' => 'SELECT p.job_id AS `Job no.`, m.unit_id AS `Machine`, COALESCE(j.mmhe_project, p.project_name) AS `Project`, p.running_no AS `Running no.`,
                    p.issue_note AS `!Issue note`, p.issue_note_no AS `Issue note no.`, p.soc_wdr_submitted AS `!SOC/WDR submitted`, p.soc_wdr_approved AS `!SOC/WDR approved`, p.soc_wdr_no AS `SOC/WDR no.`,
                    p.so_issued AS `!SO issued`, p.so_no AS `SO no.`, p.cpc_submitted AS `!CPC submitted`, p.cpc_id AS `CPC ID`, p.updated_by AS `Updated by`, p.updated_at AS `Updated`
                    FROM mmhe_paperwork p LEFT JOIN rental_jobs j ON j.id = p.job_id LEFT JOIN machines m ON m.id = j.machine_id WHERE j.deleted_at IS NULL ORDER BY p.id DESC',
            ],
            'Accounts' => [
                'Invoices' => 'SELECT l.id AS `Line no.`, l.job_id AS `Job no.`, l.machine_unit_id AS `Machine`, l.client_name AS `Client`, l.period_start AS `Period start`, l.period_end AS `Period end`,
                    l.due_date AS `Invoice due date`, l.rental_type AS `~Rental type`, l.rate AS `Rate (RM)`, l.amount_to_invoice AS `Amount to invoice (RM)`, l.stage AS `~Stage`,
                    l.invoice_no AS `Invoice no.`, l.invoice_date AS `Invoice date`, l.invoiced_amount AS `Invoiced (RM)`, l.invoiced_by AS `Invoiced by`,
                    l.payment_term_days AS `Payment term (days)`, l.payment_due_date AS `Payment due date`, l.paid_amount AS `Paid (RM)`, l.payment_date AS `Payment date`, l.payment_remarks AS `Payment remarks`,
                    l.cn_issued AS `!Credit note issued`, l.cn_no AS `Credit note no.`, l.cn_date AS `Credit note date`, l.cn_amount AS `Credit note (RM)`, l.cn_remarks AS `Credit note remarks`,
                    l.net_amount AS `Net after credit note (RM)`, l.credit_for_id AS `Credit for line no.`, l.remarks AS `Remarks`, l.flag_note AS `Note to check`
                    FROM invoice_status l ORDER BY l.due_date DESC, l.id DESC',
                'Payments' => 'SELECT p.line_id AS `Line no.`, l.invoice_no AS `Invoice no.`, l.client_name AS `Client`, l.machine_unit_id AS `Machine`, p.payment_date AS `Payment date`,
                    p.amount AS `Amount (RM)`, p.reference AS `Reference`, p.remarks AS `Remarks`, p.created_by AS `Recorded by`, p.created_at AS `Recorded`
                    FROM payments p JOIN invoice_lines l ON l.id = p.line_id WHERE p.deleted_at IS NULL AND l.deleted_at IS NULL ORDER BY p.payment_date DESC, p.id DESC',
                'Backcharges' => 'SELECT b.id AS `Backcharge no.`, b.job_id AS `Job no.`, b.service_call_id AS `Service call no.`, b.client_name AS `Client`, b.machine_unit_id AS `Machine`, b.sales_remarks AS `Remarks`,
                    b.issued AS `!Issued`, b.amount AS `Amount (RM)`, b.invoice_no AS `Invoice no.`, b.invoice_date AS `Invoice date`, b.issued_by AS `Issued by`, b.created_by AS `Created by`, b.created_at AS `Created`
                    FROM back_charges b WHERE b.deleted_at IS NULL ORDER BY b.id DESC',
            ],
            'Fleet and contacts' => [
                'Machines' => 'SELECT m.unit_id AS `Machine`, m.model AS `Model`, m.serial_no AS `Serial no.`, m.machine_type AS `~Type`, m.boom_type AS `Power option`, m.category AS `Category`, m.ownership AS `~Ownership`,
                    m.hidden AS `!Hidden`, m.deleted_at AS `Deleted`, m.in_fleet AS `!In fleet`, d.name AS `Depot`, m.engine_model AS `Engine`, m.manufacture_year AS `Year made`, m.own_date AS `Owned since`, m.current_hourmeter AS `Hourmeter`,
                    m.pma_no AS `PMA no.`, m.pma_expiry AS `PMA expiry`, m.pma_renewal_status AS `PMA renewal`, m.mmhe_epass_expiry AS `MMHE e-Pass expiry`,
                    s.last_pm_report AS `Last PM report`, s.last_pm_date AS `Last PM`, s.next_pm_due AS `Next PM due`, s.hours_since_pm AS `Hours since PM`,
                    m.pma_certificate_url AS `PMA certificate link`, m.operator_manual_url AS `Operator manual link`, m.parts_manual_url AS `Parts manual link`, m.service_manual_url AS `Service manual link`
                    FROM machines m LEFT JOIN depots d ON d.id = m.depot_id LEFT JOIN machine_service_due s ON s.machine_id = m.id ORDER BY m.unit_id',
                'Rental rates' => 'SELECT model AS `Model`, machine_type AS `~Type`, ownership AS `~Ownership`, monthly_rate AS `Monthly (RM)`, weekly_rate AS `Weekly (RM)`, daily_rate AS `Daily (RM)`,
                    monthly_cross_rent AS `Monthly cross rent (RM)`, weekly_cross_rent AS `Weekly cross rent (RM)`, daily_cross_rent AS `Daily cross rent (RM)` FROM rate_card ORDER BY model',
                'Clients' => 'SELECT name AS `Client`, customer_type AS `Type`, pic_name AS `PIC`, phone AS `Phone`, email AS `Email`, address_line1 AS `Address 1`, address_line2 AS `Address 2`, city AS `City`,
                    postcode AS `Postcode`, state AS `State`, full_address AS `Full address`, sales_pic AS `Sales PIC`, payment_term_days AS `Payment term (days)`, notes AS `Notes` FROM clients WHERE deleted_at IS NULL ORDER BY name',
                'Drivers' => 'SELECT name AS `Driver`, ic_number AS `IC no.`, phone AS `Phone`, plate_no AS `Plate no.`, company AS `Company`, notes AS `Notes` FROM drivers WHERE deleted_at IS NULL ORDER BY name',
                'Vehicles' => 'SELECT plate_no AS `Plate no.`, vehicle_type AS `Type`, tonne AS `Tonne`, dimension AS `Dimension` FROM vehicles WHERE deleted_at IS NULL ORDER BY plate_no',
            ],
            'Service' => [
                'Service calls' => 'SELECT s.id AS `Call no.`, s.job_id AS `Job no.`, m.unit_id AS `Machine`, c.name AS `Client`, s.reported_at AS `Reported`, s.reported_by AS `Reported by`, s.issue AS `Issue`,
                    s.category AS `Category`, s.engine_category AS `Engine category`, s.machine_hours AS `Machine hours`, s.assigned_to AS `Assigned to`, s.attended_at AS `Attended`, s.attended_by AS `Attended by`,
                    s.closed AS `!Closed`, s.closed_at AS `Closed on`, s.closed_by AS `Closed by`, s.service_remarks AS `Service remarks`, s.service_report_no AS `Service report no.`,
                    s.chargeable AS `!Chargeable`, s.amount_to_charge AS `To charge (RM)`, s.remarks_to_accounts AS `Remarks to accounts`, s.photo_before_url AS `Photo before`, s.photo_after_url AS `Photo after`
                    FROM service_calls s LEFT JOIN machines m ON m.id = s.machine_id LEFT JOIN rental_jobs j ON j.id = s.job_id LEFT JOIN clients c ON c.id = j.client_id
                    WHERE s.deleted_at IS NULL ORDER BY s.reported_at DESC, s.id DESC',
                'Workshop tasks' => 'SELECT t.id AS `Task no.`, t.job_id AS `Job no.`, m.unit_id AS `Machine`, t.item AS `Task`, t.description AS `Description`, t.done AS `!Done`, t.added_by AS `Added by`, t.added_at AS `Added`,
                    t.target_date AS `Target date`, t.done_by AS `Done by`, t.done_at AS `Done on` FROM service_tasks t LEFT JOIN machines m ON m.id = t.machine_id WHERE t.deleted_at IS NULL ORDER BY t.id DESC',
                'Attendances' => 'SELECT v.call_id AS `Call no.`, v.task_id AS `Task no.`, v.visited_at AS `Date`, v.attended_by AS `Attended by`, v.helpers AS `@Who helped`, v.work_done AS `Work done`
                    FROM service_visits v WHERE v.deleted_at IS NULL ORDER BY v.visited_at DESC, v.id DESC',
                'Task updates' => 'SELECT u.task_id AS `Task no.`, u.added_at AS `Date`, u.added_by AS `By`, u.note AS `Note` FROM service_task_updates u WHERE u.deleted_at IS NULL ORDER BY u.added_at DESC, u.id DESC',
                'Reports' => 'SELECT r.report_no AS `Report no.`, UPPER(r.kind) AS `Kind`, r.status AS `~Status`, COALESCE(m.unit_id, r.client_serial_no) AS `Machine`, COALESCE(m.model, r.client_model) AS `Model`, r.client_machine AS `!Client machine`,
                    r.job_id AS `Job no.`, r.inspection_type AS `Inspection type`, r.report_date AS `Report date`, r.hourmeter AS `Hourmeter`, r.customer AS `Customer`, r.site_location AS `Site`, r.power_type AS `Power`,
                    r.remarks AS `Remarks`, r.damage_notes AS `Damage`, r.inspected_by_name AS `Inspected by`, r.helpers AS `@Who helped`, r.checked_by_name AS `Checked by`, r.checked_by_date AS `Checked on`,
                    (SELECT GROUP_CONCAT(p.part_name ORDER BY p.id SEPARATOR \', \') FROM parts_replaced p WHERE p.report_id = r.id) AS `Parts replaced`,
                    (SELECT GROUP_CONCAT(CONCAT_WS(\': \', b.label, b.voltage) ORDER BY b.id SEPARATOR \', \') FROM battery_readings b WHERE b.report_id = r.id) AS `Battery voltage`,
                    r.pdf_url AS `PDF link` FROM inspection_reports r LEFT JOIN machines m ON m.id = r.machine_id WHERE r.deleted_at IS NULL ORDER BY r.report_date DESC, r.id DESC',
                'Report checklists' => 'SELECT r.report_no AS `Report no.`, a.section AS `~Section`, a.item AS `Item`, UPPER(a.result) AS `Result`, a.value AS `Value`
                    FROM checklist_answers a JOIN inspection_reports r ON r.id = a.report_id WHERE r.deleted_at IS NULL ORDER BY r.report_date DESC, r.id DESC, a.id',
                'Photos' => 'SELECT r.report_no AS `Report no.`, p.service_call_id AS `Call no.`, p.slot AS `Slot`, p.title AS `Title`, p.description AS `Description`,
                    IF(p.drive_file_id IS NULL, p.source_url, CONCAT(\'https://drive.google.com/file/d/\', p.drive_file_id, \'/view\')) AS `Link`
                    FROM photos p LEFT JOIN inspection_reports r ON r.id = p.report_id WHERE r.deleted_at IS NULL ORDER BY p.id DESC',
            ],
            'HR (private)' => [
                'Staff' => 'SELECT s.name AS `Name`, p.emp_no AS `Employee no.`, s.email AS `Email`, s.phone AS `Phone`, s.role AS `~Role`, s.active AS `!Active`, b.name AS `Supervisor`, w.label AS `Work time`, p.join_date AS `Join date`
                    FROM staff s LEFT JOIN hr_profiles p ON p.staff_id = s.id LEFT JOIN staff b ON b.id = p.supervisor_id LEFT JOIN hr_worktypes w ON w.code = p.work_type ORDER BY s.name',
                'Leave' => 'SELECT s.name AS `Name`, l.type AS `~Type`, l.start_date AS `From`, l.end_date AS `To`, l.days AS `Days`, l.status AS `~Status`, l.remarks AS `Remarks`, l.address AS `Address`,
                    (l.attachment IS NOT NULL) AS `!Attachment`, a.name AS `Decided by`, l.decided_at AS `Decided`, l.decision_note AS `Decision note`
                    FROM hr_leaves l JOIN staff s ON s.id = l.user_id LEFT JOIN staff a ON a.id = l.approver_id ORDER BY l.start_date DESC, l.id DESC',
                'Leave entitlement' => 'SELECT s.name AS `Name`, y.year AS `Year`, y.entitled AS `Entitled`, y.accumulated AS `Accumulated`, y.prev AS `From previous year`, y.note AS `Note`
                    FROM hr_leave_years y JOIN staff s ON s.id = y.user_id ORDER BY y.year DESC, s.name',
                'Time off' => 'SELECT s.name AS `Name`, t.off_date AS `Date`, t.start_time AS `From`, t.end_time AS `To`, t.hours AS `Hours`, t.status AS `~Status`, t.remarks AS `Remarks`, a.name AS `Decided by`, t.decided_at AS `Decided`
                    FROM hr_timeoffs t JOIN staff s ON s.id = t.user_id LEFT JOIN staff a ON a.id = t.approver_id ORDER BY t.off_date DESC, t.id DESC',
                'Timesheets' => 'SELECT s.name AS `Name`, t.work_date AS `Date`, t.status AS `~Status`, i.activity AS `Activity`, i.loc AS `~Location`, i.issue_no AS `Issue no.`, i.site AS `Site`, i.site_detail AS `Site detail`,
                    i.owner_name AS `Owner`, i.machine_id AS `Machine`, i.hours AS `Hours`, i.description AS `Description`, t.hours AS `Day total`, t.notes AS `Day notes`, a.name AS `Decided by`
                    FROM hr_timesheets t JOIN staff s ON s.id = t.user_id LEFT JOIN hr_timesheet_items i ON i.ts_id = t.id LEFT JOIN staff a ON a.id = t.approver_id ORDER BY t.work_date DESC, s.name, i.id',
                'Timesheet reject comments' => 'SELECT s.name AS `Name`, r.work_date AS `Date`, r.note AS `Comment`, r.rejected_by AS `Rejected by`, r.rejected_at AS `Rejected`, r.closed_at AS `Closed`
                    FROM hr_timesheet_rejects r JOIN staff s ON s.id = r.user_id ORDER BY r.work_date DESC, s.name, r.id',
                'Attendance' => 'SELECT s.name AS `Name`, a.in_at AS `Clock in`, a.out_at AS `Clock out` FROM hr_attendance a JOIN staff s ON s.id = a.user_id ORDER BY a.in_at DESC, a.id DESC',
                'Attendance clock' => 'SELECT s.name AS `Name`, c.work_date AS `Date`, c.in_time AS `Clock in`, c.out_time AS `Clock out` FROM hr_clock_days c JOIN staff s ON s.id = c.user_id ORDER BY c.work_date DESC, s.name',
                'Holidays' => 'SELECT hdate AS `Date`, name AS `Holiday` FROM hr_holidays ORDER BY hdate DESC',
            ],
        ];
    }
}
