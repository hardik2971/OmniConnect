<?php

namespace App\Mail\Reports;

/** Weekly WhatsApp calls analytics report with the call-level CSV attached. */
class WhatsAppCallsReportMail extends ReportMail
{
    protected function viewName(): string
    {
        return 'emails.reports.whatsapp-calls';
    }

    protected function subjectLine(): string
    {
        return 'Weekly WhatsApp Calls Analytics Report – Business ID '.($this->values['businessCode'] ?? '');
    }
}
