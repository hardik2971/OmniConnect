<?php

namespace App\Mail\Reports;

/** Weekly team-inbox analytics report with the ticket-level CSV attached. */
class InboxReportMail extends ReportMail
{
    protected function viewName(): string
    {
        return 'emails.reports.inbox';
    }

    protected function subjectLine(): string
    {
        return 'Weekly Team Inbox Analytics Report – Business ID '.($this->values['businessCode'] ?? '');
    }
}
