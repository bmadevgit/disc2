<?php

declare(strict_types=1);

namespace App\Domain\CaseFile;

/** Formal Thai administrative choices and labels for Investigation Dossiers (สำนวนสืบสวน). */
final class InvestigationOptions
{
    public const DOSSIER_TYPES = CaseType::CHOICES;

    public const SUSPECT_MODES = [
        'unknown' => 'ยังไม่ทราบตัวผู้กระทำผิด',
        'known' => 'ทราบตัวผู้กระทำผิด',
    ];

    public const PERSONNEL_TYPE_STANDALONE = [
        'ยังไม่ระบุ',
    ];

    public const PERSONNEL_TYPE_GROUPS = [
        'ข้าราชการกรุงเทพมหานคร' => [
            'ข้าราชการกรุงเทพมหานครสามัญ',
            'ข้าราชการครูและบุคลากรทางการศึกษากรุงเทพมหานคร',
            'ข้าราชการกรุงเทพมหานครในสถาบันอุดมศึกษา',
        ],
        'บุคลากรกรุงเทพมหานคร' => [
            'ลูกจ้างประจำ',
            'ลูกจ้างชั่วคราว',
            'พนักงานกรุงเทพมหานคร',
        ],
        'หน่วยงานและบุคลากรอื่น' => [
            'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
            'บุคลากรประเภทอื่น (โปรดระบุ)',
        ],
    ];

    public const OTHER_PERSONNEL_TYPES = [
        'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
        'บุคลากรประเภทอื่น (โปรดระบุ)',
    ];

    public const PERSONNEL_TYPES = [
        'ยังไม่ระบุ',
        'ข้าราชการกรุงเทพมหานครสามัญ',
        'ข้าราชการครูและบุคลากรทางการศึกษากรุงเทพมหานคร',
        'ข้าราชการกรุงเทพมหานครในสถาบันอุดมศึกษา',
        'ลูกจ้างประจำ',
        'ลูกจ้างชั่วคราว',
        'พนักงานกรุงเทพมหานคร',
        'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
        'บุคลากรประเภทอื่น (โปรดระบุ)',
    ];

    /** Legacy values retained for backward compatibility with existing records. */
    public const LEGACY_PERSONNEL_TYPES = [
        'พนักงานราชการ',
        'อาสาสมัคร/อื่นๆ',
    ];

    public const SUSPECT_STATUSES = [
        'ยังไม่ทราบสถานภาพ',
        'ปฏิบัติงานอยู่',
        'พักราชการ/พักงาน',
        'ให้ออกจากราชการ/งานไว้ก่อน',
        'เกษียณอายุ',
        'ลาออก',
        'ให้ออกจากราชการ/งาน',
        'ถูกปลดออก/ไล่ออก/เลิกจ้าง',
        'สิ้นสุดระยะเวลาการจ้าง/สัญญาจ้าง',
        'เสียชีวิต',
        'อื่น ๆ',
    ];

    /** Legacy values retained for backward compatibility with existing records. */
    public const LEGACY_SUSPECT_STATUSES = [
        'ปฏิบัติราชการอยู่',
        'โอนย้าย',
        'เกษียณอายุราชการ',
        'ถูกสั่งพักราชการ',
    ];

    public const OTHER_STATUS = 'อื่น ๆ';

    public const ACTION_TYPES = [
        'conduct' => 'ดำเนินการสืบสวน',
        'skip' => 'ไม่ต้องดำเนินการสืบสวน',
    ];

    public const INVESTIGATION_METHODS = [
        'authority_direct' => 'ผู้มีอำนาจดำเนินการเอง',
        'assigned_officer' => 'มอบหมายเจ้าหน้าที่ดำเนินการ',
        'fact_checking_committee' => 'แต่งตั้งคณะกรรมการตรวจสอบข้อเท็จจริง',
        'fact_finding_committee' => 'แต่งตั้งคณะกรรมการสืบสวนข้อเท็จจริง',
    ];

    public const DIRECT_METHODS = ['authority_direct', 'assigned_officer'];
    public const COMMITTEE_METHODS = ['fact_checking_committee', 'fact_finding_committee'];

    public const SKIP_REASON_CATEGORIES = [
        'ความผิดปรากฏชัดแจ้ง',
        'มีคำพิพากษาถึงที่สุดแล้ว',
        'ป.ป.ช./ป.ป.ท. ชี้มูลความผิดแล้ว',
        'กรณีอื่นๆ ตามกฎ ก.ก.',
    ];

    public const REPORT_OUTCOMES = [
        'มีมูล (เห็นควรดำเนินการทางวินัย)',
        'ไม่มีมูล (เห็นควรยุติเรื่อง)',
        'ให้ดำเนินการสืบสวนเพิ่มเติมด้วยวิธีอื่น',
        'ส่งต่อชั้นสอบสวน (งดสืบสวนตามระเบียบ)',
        'อื่นๆ',
    ];

    /** Part 1 (1.1.3) & Part 2 (3.1) report outcome choices. */
    public const RESULT_REPORT_OUTCOMES = [
        'มีมูล' => 'มีมูล',
        'ไม่มีมูล' => 'ไม่มีมูล',
        'อื่นๆ' => 'อื่นๆ (โปรดระบุ)',
    ];

    /** Part 1 (1.3.1) severity choices when 1.1.3 is มีมูล. */
    public const RESULT_SEVERITIES = [
        'ร้ายแรง' => 'ร้ายแรง (วินัยอย่างร้ายแรง)',
        'ไม่ร้ายแรง' => 'ไม่ร้ายแรง (วินัยไม่ร้ายแรง)',
    ];

    /** Part 1 (1.2.5) commander consideration choices. */
    public const COMMANDER_DECISIONS_PART1 = [
        'ยุติเรื่อง' => 'ยุติเรื่อง',
        'ให้สืบสวนเพิ่มเติม' => 'ให้สืบสวนเพิ่มเติม',
        'อื่นๆ' => 'อื่นๆ (โปรดระบุ)',
    ];

    /** Part 2 (3.2) commander consideration choices (committee/individual level). */
    public const COMMANDER_DECISIONS_PART2 = [
        'ดำเนินการทางวินัย' => 'ดำเนินการทางวินัย',
        'ยุติเรื่อง' => 'ยุติเรื่อง',
        'ส่งต่อผู้มีอำนาจ' => 'ส่งต่อผู้มีอำนาจ',
        'ไม่อาจดำเนินการทางวินัยต่อไปได้' => 'ไม่อาจดำเนินการทางวินัยต่อไปได้',
        'สืบสวนเพิ่มเติม' => 'สืบสวนเพิ่มเติม',
        'อื่นๆ' => 'อื่นๆ (โปรดระบุ)',
    ];

    public const EVENT_LABELS = [
        'dossier_created' => 'สร้างสำนวนสืบสวน',
        'suspect_updated' => 'ระบุ/แก้ไขข้อมูลผู้ถูกกล่าวหา',
        'action_method_updated' => 'วิธีดำเนินการและชุดสืบสวน',
        'extension_updated' => 'บันทึกขยายระยะเวลาดำเนินการ',
        'result_reported' => 'บันทึกผลการสืบสวน',
    ];

    public static function isValidDossierType(string $type): bool
    {
        return in_array($type, self::DOSSIER_TYPES, true) || CaseType::isValid($type);
    }

    public static function isOtherDossierType(string $type): bool
    {
        return CaseType::isOther($type);
    }

    public static function isDirectMethod(string $method): bool
    {
        return in_array($method, self::DIRECT_METHODS, true);
    }

    public static function isCommitteeMethod(string $method): bool
    {
        return in_array($method, self::COMMITTEE_METHODS, true);
    }

    public static function methodLabel(string $method): string
    {
        return self::INVESTIGATION_METHODS[$method] ?? $method;
    }

    public static function suspectModeLabel(string $mode): string
    {
        return self::SUSPECT_MODES[$mode] ?? $mode;
    }

    public static function actionTypeLabel(string $actionType): string
    {
        return self::ACTION_TYPES[$actionType] ?? $actionType;
    }

    public static function isValidPersonnelType(string $type): bool
    {
        return in_array($type, self::PERSONNEL_TYPES, true) || in_array($type, self::LEGACY_PERSONNEL_TYPES, true);
    }

    public static function requiresOtherPersonnelDetail(string $type): bool
    {
        return in_array($type, self::OTHER_PERSONNEL_TYPES, true);
    }

    public static function isValidSuspectStatus(string $status): bool
    {
        return in_array($status, self::SUSPECT_STATUSES, true) || in_array($status, self::LEGACY_SUSPECT_STATUSES, true);
    }

    public static function requiresRemarksForStatus(string $status): bool
    {
        return $status === self::OTHER_STATUS;
    }

    public static function personnelGroup(string $type): string
    {
        foreach (self::PERSONNEL_TYPE_GROUPS as $group => $items) {
            if (in_array($type, $items, true)) {
                return $group;
            }
        }
        return '';
    }
}
