<?php

namespace App\Mail\Reports;

/** Daily / weekly / monthly account summary report. */
class AccountReportMail extends ReportMail
{
    protected function viewName(): string
    {
        return 'emails.reports.account';
    }

    protected function subjectLine(): string
    {
        return ($this->values['cadence'] ?? 'Scheduled').' account report – Business ID '.($this->values['businessCode'] ?? '');
    }
}
