<?php

declare(strict_types=1);

namespace App\Domain\Access;

enum AccessRole: string
{
    case Anonymous = 'anonymous';
    case Admin = 'admin';
    case Executive = 'executive';
    case AgencyHead = 'agency_head';
    case DivisionHead = 'division_head';
    case GroupHead = 'group_head';
    case CaseOwner = 'case_owner';

    /** @return array<string, string> */
    public static function assignableLabels(): array
    {
        return [
            self::Admin->value => 'ผู้ดูแลระบบ',
            self::Executive->value => 'ผู้บริหารระดับสูง',
            self::AgencyHead->value => 'หัวหน้าหน่วยงาน',
            self::DivisionHead->value => 'หัวหน้าส่วนราชการ',
            self::GroupHead->value => 'หัวหน้าฝ่าย/กลุ่มงาน',
            self::CaseOwner->value => 'นิติกรเจ้าของสำนวน / เจ้าของสำนวน',
        ];
    }

    /** @return list<string> */
    public static function assignableValues(): array
    {
        return array_keys(self::assignableLabels());
    }

    /** @return array<string, string> */
    public static function assignableDescriptions(): array
    {
        return [
            self::Admin->value => 'จัดการสิทธิ์ผู้ใช้งานระบบ (roles.php) และดู/สร้าง/แก้ไขสำนวนที่ตนเองสร้าง',
            self::Executive->value => 'ดูข้อมูลสำนวนและสถิติภาพรวมทุกหน่วยงาน รวมถึงสร้างและแก้ไขสำนวนที่ตนเองสร้าง',
            self::AgencyHead->value => 'ดูข้อมูลสำนวนภายในหน่วยงาน (UnitLevel1) รวมถึงสร้างและแก้ไขสำนวนที่ตนเองสร้าง',
            self::DivisionHead->value => 'ดูข้อมูลสำนวนภายในส่วนราชการ (UnitLevel2) รวมถึงสร้างและแก้ไขสำนวนที่ตนเองสร้าง',
            self::GroupHead->value => 'ดูข้อมูลสำนวนภายในฝ่าย/กลุ่มงาน (UnitLevel3) รวมถึงสร้างและแก้ไขสำนวนที่ตนเองสร้าง',
            self::CaseOwner->value => 'สร้าง แก้ไข และดูข้อมูลสำนวนที่ตนเองเป็นผู้สร้าง',
        ];
    }
}
