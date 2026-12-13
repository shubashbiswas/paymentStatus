<?php

/**
 * @file plugins/generic/paymentStatus/classes/ReceiptGenerator.php
 *
 * Copyright (c) 2026
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Generates professional A4 PDF Pro-Forma Invoices (for PENDING articles) and
 * Official Payment Receipts / Waiver Confirmations (for PAID / WAIVED articles)
 * using mPDF (bundled in OJS core).
 */

namespace APP\plugins\generic\paymentStatus\classes;

use APP\file\PublicFileManager;
use PKP\context\Context;

class ReceiptGenerator
{
    /**
     * Generate binary PDF bytes for the given payment record.
     *
     * @param array<string, mixed> $record
     * @param array<string, string> $methodSettings
     * @param array<int, array<string, mixed>>|null $paymentMethods
     */
    public function generatePdf(Context $context, array $record, array $methodSettings, string $generatedAt, ?array $paymentMethods = null): string
    {
        $html = $this->renderHtml($context, $record, $methodSettings, $generatedAt, true, $paymentMethods);

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ojs-ps-mpdf';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 18,
            'tempDir' => is_dir($tmpDir) ? $tmpDir : sys_get_temp_dir(),
        ]);

        $status = (string) ($record['status'] ?? 'PENDING');
        $subId = (int) ($record['submission_id'] ?? 0);
        $titlePrefix = $status === 'PAID' ? 'Payment Receipt' : ($status === 'WAIVED' ? 'Fee Waiver Confirmation' : 'Pro-Forma Invoice');

        $mpdf->SetTitle($titlePrefix . ' #' . $subId);
        $mpdf->SetAuthor((string) $context->getLocalizedName());
        $mpdf->SetCreator('OJS Payment Status Plugin');

        $contactEmail = (string) ($context->getData('contactEmail') ?: '');
        $footerLeft = htmlspecialchars((string) $context->getLocalizedName(), ENT_QUOTES, 'UTF-8')
            . ($contactEmail !== '' ? '  |  ' . htmlspecialchars($contactEmail, ENT_QUOTES, 'UTF-8') : '');
        $footerRight = htmlspecialchars($generatedAt, ENT_QUOTES, 'UTF-8');

        $mpdf->SetHTMLFooter(
            '<table width="100%" style="border-top:1px solid #cbd5e1;padding-top:6px;font-family:DejaVu Sans,sans-serif;font-size:8pt;color:#64748b;">'
            . '<tr><td>' . $footerLeft . '</td><td align="right">' . $footerRight . ' &nbsp;|&nbsp; Page {PAGENO}/{nbpg}</td></tr>'
            . '</table>'
        );

        $mpdf->WriteHTML($html);
        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    /**
     * Render clean HTML (compatible with both mPDF and browser print fallback).
     *
     * @param array<string, mixed> $record
     * @param array<string, string> $methodSettings
     * @param array<int, array<string, mixed>>|null $paymentMethods
     */
    public function renderHtml(Context $context, array $record, array $methodSettings, string $generatedAt, bool $forPdf = false, ?array $paymentMethods = null): string
    {
        $status = (string) ($record['status'] ?? 'PENDING');
        $isPaid = $status === 'PAID';
        $isWaived = $status === 'WAIVED';
        $isPending = !$isPaid && !$isWaived;

        $subId = (int) ($record['submission_id'] ?? 0);
        $feeTypeId = (int) ($record['fee_type_id'] ?? 0);
        $contextId = (int) $context->getId();

        $docTitle = $isPaid
            ? __('plugins.generic.paymentStatus.receipt.title')
            : ($isWaived ? __('plugins.generic.paymentStatus.receipt.waiverTitle') : __('plugins.generic.paymentStatus.invoice.title'));

        $refPrefix = $isPaid ? 'RCP' : ($isWaived ? 'WVR' : 'INV');
        $refNo = sprintf('%s-%d-%05d-%d', $refPrefix, $contextId, $subId, $feeTypeId);

        $journalName = $this->esc((string) $context->getLocalizedName());
        $publisher = $this->esc((string) ($context->getData('publisherInstitution') ?? ''));
        $onlineIssn = $this->esc((string) ($context->getData('onlineIssn') ?? ''));
        $printIssn = $this->esc((string) ($context->getData('printIssn') ?? ''));
        $contactEmail = $this->esc((string) ($context->getData('contactEmail') ?? ''));
        $contactName = $this->esc((string) ($context->getData('contactName') ?? ''));

        $subTitle = $this->esc((string) ($record['title'] ?? ('Submission #' . $subId)));
        $authorName = $this->esc((string) ($record['author_name'] ?? ''));
        $feeType = $this->esc((string) ($record['fee_type'] ?? ''));
        $currency = $this->esc((string) ($record['currency'] ?? 'USD'));
        $amount = $this->esc((string) ($record['amount'] ?? '0.00'));
        $dateFormatted = $this->esc((string) ($record['date_formatted'] ?? '–'));
        $method = $this->esc((string) ($record['payment_method'] ?? ''));
        $txRef = $this->esc((string) ($record['proof_transaction_ref'] ?? ''));
        $payerName = $this->esc((string) ($record['proof_payer_name'] ?? ''));
        $isOverdue = !empty($record['is_overdue']);
        $pendingDays = (int) ($record['pending_days'] ?? 0);

        $accent = $isPaid ? '#166534' : ($isWaived ? '#0369a1' : '#0f2942');
        $accentSoft = $isPaid ? '#f0fdf4' : ($isWaived ? '#f0f9ff' : '#f8fafc');
        $badgeBg = $isPaid ? '#dcfce7' : ($isWaived ? '#e0f2fe' : ($isOverdue ? '#fee2e2' : '#fef3c7'));
        $badgeColor = $isPaid ? '#166534' : ($isWaived ? '#0369a1' : ($isOverdue ? '#991b1b' : '#92400e'));
        $badgeText = $isPaid
            ? __('plugins.generic.paymentStatus.pdf.paidInFull')
            : ($isWaived ? __('plugins.generic.paymentStatus.waived') : ($isOverdue ? __('plugins.generic.paymentStatus.pdf.paymentOverdue') : __('plugins.generic.paymentStatus.pdf.paymentDue')));

        $logoHtml = $this->resolveLogoImgTag($context, $forPdf);

        $issnParts = [];
        if ($onlineIssn !== '') {
            $issnParts[] = 'e-ISSN: ' . $onlineIssn;
        }
        if ($printIssn !== '') {
            $issnParts[] = 'p-ISSN: ' . $printIssn;
        }
        $issnLine = $issnParts ? '<div class="muted">' . implode(' &nbsp;·&nbsp; ', $issnParts) . '</div>' : '';
        $publisherLine = $publisher !== '' ? '<div class="publisher">' . $publisher . '</div>' : '';
        $contactLine = $contactEmail !== '' ? '<div class="muted">' . ($contactName !== '' ? $contactName . ' · ' : '') . $contactEmail . '</div>' : '';

        // Left metadata card
        $leftLabel = $isPending ? __('plugins.generic.paymentStatus.pdf.billedTo') : __('plugins.generic.paymentStatus.pdf.receivedFrom');
        $leftHtml = '<div class="cardTitle">' . $this->esc($leftLabel) . '</div>';
        if ($payerName !== '' && !$isPending) {
            $leftHtml .= '<div class="strong">' . $payerName . '</div>';
            if ($authorName !== '') {
                $leftHtml .= '<div class="muted">' . $this->esc(__('plugins.generic.paymentStatus.author')) . ': ' . $authorName . '</div>';
            }
        } elseif ($authorName !== '') {
            $leftHtml .= '<div class="strong">' . $authorName . '</div>';
        } else {
            $leftHtml .= '<div class="strong">' . $this->esc(__('plugins.generic.paymentStatus.pdf.correspondingAuthor')) . '</div>';
        }
        $leftHtml .= '<div class="metaItem"><strong>' . $this->esc(__('plugins.generic.paymentStatus.submission')) . ':</strong> #' . $subId . '</div>';

        // Right metadata card
        $metaRows = [
            [$isPending ? __('plugins.generic.paymentStatus.pdf.invoiceNumber') : __('plugins.generic.paymentStatus.pdf.receiptNumber'), $refNo],
            [$isPending ? __('plugins.generic.paymentStatus.pdf.issueDate') : __('plugins.generic.paymentStatus.pdf.paymentDate'), $isPending ? $this->esc(date('Y-m-d')) : $dateFormatted],
        ];
        if ($isPending && $dateFormatted !== '–') {
            $dueNote = $dateFormatted . ($pendingDays > 0 ? ' (' . $pendingDays . 'd)' : '');
            $metaRows[] = [__('plugins.generic.paymentStatus.pdf.requestedDate'), $this->esc($dueNote)];
        }
        if (!$isPending && $method !== '') {
            $metaRows[] = [__('plugins.generic.paymentStatus.paymentMethod'), $method];
        }
        if ($txRef !== '') {
            $metaRows[] = [__('plugins.generic.paymentStatus.pdf.transactionRef'), $txRef];
        }
        $rightHtml = '<div class="cardTitle">' . $this->esc(__('plugins.generic.paymentStatus.pdf.documentDetails')) . '</div><table class="metaTable">';
        foreach ($metaRows as $pair) {
            $rightHtml .= '<tr><td class="metaKey">' . $this->esc((string) $pair[0]) . '</td><td class="metaVal">' . $this->esc((string) $pair[1]) . '</td></tr>';
        }
        $rightHtml .= '</table>';

        // Totals block
        $subtotal = $isWaived ? '0.00' : $amount;
        $waiverAmt = $isWaived ? $amount : '0.00';
        $totalLabel = $isPending ? __('plugins.generic.paymentStatus.pdf.totalDue') : ($isWaived ? __('plugins.generic.paymentStatus.pdf.totalCharged') : __('plugins.generic.paymentStatus.pdf.totalPaid'));
        $balanceValue = $isPending ? ($currency . ' ' . $amount) : ($currency . ' 0.00');

        // Payment instructions block (for pending invoices)
        $instructionsHtml = '';
        if ($isPending) {
            $instructionsHtml = $this->buildInvoicePaymentMethodsHtml($methodSettings, $subId, $paymentMethods);
        } else {
            $verifyMsg = $isWaived
                ? __('plugins.generic.paymentStatus.pdf.waiverNotice', ['journalName' => (string) $context->getLocalizedName()])
                : __('plugins.generic.paymentStatus.pdf.receiptNotice', ['journalName' => (string) $context->getLocalizedName()]);
            $instructionsHtml = '<div class="noticeBox"><strong>' . $this->esc(__('plugins.generic.paymentStatus.pdf.verificationHeading')) . '</strong><br>'
                . $this->esc($verifyMsg) . '</div>';
        }

        $printToolbar = $forPdf ? '' : '<div class="no-print toolbar"><button type="button" class="printBtn" onclick="window.print()">' . $this->esc(__('plugins.generic.paymentStatus.receipt.printPdf')) . '</button></div>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $this->esc($docTitle) . ' — #' . $subId . '</title>'
            . '<style>'
            . 'body{font-family:DejaVu Sans,Arial,Helvetica,sans-serif;font-size:9.5pt;line-height:1.45;color:#1e293b;margin:0;padding:' . ($forPdf ? '0' : '24px') . ';background:' . ($forPdf ? '#ffffff' : '#f1f5f9') . ';}'
            . '.sheet{' . ($forPdf ? 'width:100%;' : 'max-width:780px;margin:0 auto;background:#fff;padding:28px;border:1px solid #cbd5e1;border-radius:6px;') . '}'
            . '.topBar{height:6px;background:' . $accent . ';margin-bottom:14px;}'
            . '.headerTable{width:100%;border-collapse:collapse;margin-bottom:16px;}'
            . '.headerTable td{vertical-align:top;}'
            . '.journal{font-size:14pt;font-weight:bold;color:#0f172a;margin-bottom:3px;}'
            . '.publisher{font-size:9.5pt;font-weight:bold;color:#334155;margin-bottom:2px;}'
            . '.muted{font-size:8.5pt;color:#64748b;}'
            . '.docTitle{font-size:17pt;font-weight:bold;color:' . $accent . ';text-align:right;letter-spacing:0.5px;margin:0 0 6px;}'
            . '.statusPill{display:inline-block;padding:4px 10px;border-radius:12px;font-size:8pt;font-weight:bold;text-transform:uppercase;background:' . $badgeBg . ';color:' . $badgeColor . ';}'
            . '.infoGrid{width:100%;border-collapse:separate;border-spacing:0;margin-bottom:16px;}'
            . '.infoCell{width:49%;vertical-align:top;padding:11px 13px;background:' . $accentSoft . ';border:1px solid #e2e8f0;border-radius:4px;}'
            . '.infoSpacer{width:2%;}'
            . '.cardTitle{font-size:7.5pt;font-weight:bold;text-transform:uppercase;letter-spacing:0.6px;color:#64748b;margin-bottom:6px;}'
            . '.strong{font-size:10pt;font-weight:bold;color:#0f172a;margin-bottom:4px;}'
            . '.metaItem{font-size:8.5pt;color:#334155;margin-top:4px;}'
            . '.metaTable{width:100%;border-collapse:collapse;}'
            . '.metaTable td{padding:2px 0;font-size:8.5pt;vertical-align:top;}'
            . '.metaKey{color:#64748b;width:44%;}'
            . '.metaVal{color:#0f172a;font-weight:bold;text-align:right;}'
            . '.itemsTable{width:100%;border-collapse:collapse;margin-bottom:14px;}'
            . '.itemsTable th{background:#0f2942;color:#ffffff;font-size:8pt;text-transform:uppercase;letter-spacing:0.4px;padding:8px 10px;text-align:left;}'
            . '.itemsTable th.num,.itemsTable td.num{text-align:right;}'
            . '.itemsTable td{padding:10px;border-bottom:1px solid #e2e8f0;vertical-align:top;font-size:9pt;}'
            . '.itemTitle{font-weight:bold;color:#0f172a;margin-bottom:3px;}'
            . '.itemSub{font-size:8.5pt;color:#475569;}'
            . '.summaryWrap{width:100%;border-collapse:collapse;margin-bottom:18px;}'
            . '.summaryTable{width:280px;border-collapse:collapse;margin-left:auto;}'
            . '.summaryTable td{padding:5px 10px;font-size:9pt;border-bottom:1px solid #e2e8f0;}'
            . '.summaryTable tr.grand td{background:' . $accent . ';color:#ffffff;font-weight:bold;font-size:10.5pt;border-bottom:0;padding:8px 10px;}'
            . '.summaryTable tr.balance td{background:#f8fafc;font-weight:bold;color:#0f172a;}'
            . '.methodsBox{border:1px solid #cbd5e1;border-left:4px solid #006798;background:#f8fafc;padding:12px 14px;border-radius:4px;margin-bottom:12px;}'
            . '.methodsTitle{font-size:9.5pt;font-weight:bold;color:#0f2942;margin:0 0 6px;}'
            . '.methodsGrid{width:100%;border-collapse:collapse;margin-top:6px;}'
            . '.methodsGrid td{vertical-align:top;padding:6px 8px 6px 0;font-size:8.25pt;color:#334155;}'
            . '.methodHeading{font-weight:bold;color:#006798;margin-bottom:3px;font-size:8.5pt;}'
            . '.noticeBox{border:1px solid #bbf7d0;border-left:4px solid ' . $accent . ';background:' . $accentSoft . ';padding:11px 14px;border-radius:4px;font-size:8.5pt;color:#334155;}'
            . '.toolbar{max-width:780px;margin:0 auto 12px;text-align:right;}'
            . '.printBtn{padding:8px 14px;background:#006798;color:#fff;border:0;border-radius:4px;font-weight:bold;cursor:pointer;}'
            . '@media print{body{background:#fff;padding:0;}.sheet{border:0;padding:0;}.no-print{display:none!important;}}'
            . '</style></head><body>'
            . $printToolbar
            . '<div class="sheet">'
            . '<div class="topBar"></div>'
            . '<table class="headerTable"><tr>'
            . '<td width="58%">' . $logoHtml . '<div class="journal">' . $journalName . '</div>' . $publisherLine . $issnLine . $contactLine . '</td>'
            . '<td width="42%" align="right"><div class="docTitle">' . $this->esc($docTitle) . '</div><span class="statusPill">' . $this->esc($badgeText) . '</span></td>'
            . '</tr></table>'
            . '<table class="infoGrid"><tr>'
            . '<td class="infoCell">' . $leftHtml . '</td>'
            . '<td class="infoSpacer"></td>'
            . '<td class="infoCell">' . $rightHtml . '</td>'
            . '</tr></table>'
            . '<table class="itemsTable">'
            . '<thead><tr>'
            . '<th>' . $this->esc(__('plugins.generic.paymentStatus.pdf.description')) . '</th>'
            . '<th class="num" width="12%">' . $this->esc(__('plugins.generic.paymentStatus.pdf.qty')) . '</th>'
            . '<th class="num" width="22%">' . $this->esc(__('plugins.generic.paymentStatus.pdf.unitAmount')) . '</th>'
            . '<th class="num" width="22%">' . $this->esc(__('plugins.generic.paymentStatus.amount')) . '</th>'
            . '</tr></thead>'
            . '<tbody><tr>'
            . '<td><div class="itemTitle">' . $feeType . '</div><div class="itemSub">#' . $subId . ' — ' . $subTitle . '</div></td>'
            . '<td class="num">1</td>'
            . '<td class="num">' . $currency . ' ' . $amount . '</td>'
            . '<td class="num"><strong>' . $currency . ' ' . $amount . '</strong></td>'
            . '</tr></tbody>'
            . '</table>'
            . '<table class="summaryWrap"><tr><td align="right">'
            . '<table class="summaryTable">'
            . '<tr><td>' . $this->esc(__('plugins.generic.paymentStatus.pdf.subtotal')) . '</td><td align="right">' . $currency . ' ' . $subtotal . '</td></tr>'
            . '<tr><td>' . $this->esc(__('plugins.generic.paymentStatus.pdf.waiverDiscount')) . '</td><td align="right">' . $currency . ' ' . $waiverAmt . '</td></tr>'
            . '<tr class="grand"><td>' . $this->esc($totalLabel) . '</td><td align="right">' . $currency . ' ' . ($isWaived ? '0.00' : $amount) . '</td></tr>'
            . '<tr class="balance"><td>' . $this->esc(__('plugins.generic.paymentStatus.pdf.balanceDue')) . '</td><td align="right">' . $balanceValue . '</td></tr>'
            . '</table>'
            . '</td></tr></table>'
            . $instructionsHtml
            . '</div></body></html>';
    }

    /**
     * Build the Payment Methods & Reference block for pending Pro-Forma Invoices.
     *
     * @param array<string, string> $ms
     * @param array<int, array<string, mixed>>|null $paymentMethods
     */
    protected function buildInvoicePaymentMethodsHtml(array $ms, int $subId, ?array $paymentMethods = null): string
    {
        $cols = [];

        if ($paymentMethods !== null) {
            foreach ($paymentMethods as $method) {
                $heading = $this->esc((string) ($method['title'] ?? ''));
                if (!empty($method['badge'])) {
                    $heading .= ' <span class="muted">(' . $this->esc((string) $method['badge']) . ')</span>';
                }
                $lines = [];
                if (!empty($method['actionUrl'])) {
                    $urlEsc = $this->esc((string) $method['actionUrl']);
                    $lines[] = '<a href="' . $urlEsc . '" style="color:#006798;">' . $urlEsc . '</a>';
                }
                foreach ((array) ($method['fields'] ?? []) as $field) {
                    if (!empty($field['label']) && !empty($field['value'])) {
                        $lines[] = $this->esc((string) $field['label'] . ': ' . (string) $field['value']);
                    }
                }
                if (!$lines && !empty($method['subtitle'])) {
                    $lines[] = $this->esc((string) $method['subtitle']);
                }
                if ($heading !== '') {
                    $cols[] = '<div class="methodHeading">' . $heading . '</div>' . implode('<br>', $lines);
                }
            }
        } else {
            $bankLines = array_filter([
                !empty($ms['bankAccountName']) ? __('plugins.generic.paymentStatus.accountName') . ': ' . $ms['bankAccountName'] : '',
                !empty($ms['bankName']) ? __('plugins.generic.paymentStatus.bankName') . ': ' . $ms['bankName'] : '',
                !empty($ms['bankBranchName']) ? __('plugins.generic.paymentStatus.branchName') . ': ' . $ms['bankBranchName'] : '',
                !empty($ms['bankAccountNumber']) ? __('plugins.generic.paymentStatus.accountNumber') . ': ' . $ms['bankAccountNumber'] : '',
                !empty($ms['bankSwiftCode']) ? __('plugins.generic.paymentStatus.swiftCode') . ': ' . $ms['bankSwiftCode'] : '',
                !empty($ms['bankCountry']) ? __('plugins.generic.paymentStatus.country') . ': ' . $ms['bankCountry'] : '',
            ]);
            if ($bankLines) {
                $cols[] = '<div class="methodHeading">' . $this->esc(__('plugins.generic.paymentStatus.bankTransfer')) . '</div>'
                    . implode('<br>', array_map([$this, 'esc'], $bankLines));
            }

            $otherLines = [];
            if (!empty($ms['paypalUrl'])) {
                $urlEsc = $this->esc($ms['paypalUrl']);
                $otherLines[] = '<div class="methodHeading">' . $this->esc(__('plugins.generic.paymentStatus.onlinePayment')) . '</div>'
                    . '<a href="' . $urlEsc . '" style="color:#006798;">' . $urlEsc . '</a>';
            }
            $intlLines = array_filter([
                !empty($ms['intlName']) ? __('plugins.generic.paymentStatus.name') . ': ' . $ms['intlName'] : '',
                !empty($ms['intlContactNumber']) ? __('plugins.generic.paymentStatus.contactNumber') . ': ' . $ms['intlContactNumber'] : '',
                !empty($ms['intlCountry']) ? __('plugins.generic.paymentStatus.country') . ': ' . $ms['intlCountry'] : '',
            ]);
            if ($intlLines) {
                $otherLines[] = '<div class="methodHeading" style="margin-top:6px;">' . $this->esc(__('plugins.generic.paymentStatus.internationalTransfer')) . '</div>'
                    . implode('<br>', array_map([$this, 'esc'], $intlLines));
            }
            if ($otherLines) {
                $cols[] = implode('<br>', $otherLines);
            }
        }

        $note = $this->esc(__('plugins.generic.paymentStatus.pdf.invoiceReferenceNote', ['submissionId' => $subId]));
        $gridHtml = '';
        if ($cols) {
            $rows = array_chunk($cols, 2);
            $gridHtml = '<table class="methodsGrid">';
            foreach ($rows as $rowCols) {
                $width = count($rowCols) === 2 ? '50%' : '100%';
                $gridHtml .= '<tr>';
                foreach ($rowCols as $colHtml) {
                    $gridHtml .= '<td width="' . $width . '"' . (count($rowCols) === 1 && count($cols) > 1 ? ' colspan="2"' : '') . '>' . $colHtml . '</td>';
                }
                $gridHtml .= '</tr>';
            }
            $gridHtml .= '</table>';
        }

        return '<div class="methodsBox">'
            . '<div class="methodsTitle">' . $this->esc(__('plugins.generic.paymentStatus.pdf.paymentInstructions')) . '</div>'
            . '<div class="muted">' . $note . '</div>'
            . $gridHtml
            . '</div>';
    }

    protected function resolveLogoImgTag(Context $context, bool $forPdf): string
    {
        $logo = $context->getLocalizedData('pageHeaderLogoImage') ?: $context->getData('pageHeaderLogoImage');
        if (is_array($logo) && isset($logo['uploadName'])) {
            $uploadName = (string) $logo['uploadName'];
        } elseif (is_array($logo)) {
            $first = reset($logo);
            $uploadName = is_array($first) && isset($first['uploadName']) ? (string) $first['uploadName'] : '';
        } else {
            $uploadName = '';
        }

        if ($uploadName === '') {
            return '';
        }

        $publicFileManager = new PublicFileManager();
        $relPath = $publicFileManager->getContextFilesPath($context->getId()) . '/' . $uploadName;
        $absPath = rtrim(BASE_SYS_DIR, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        if (!is_file($absPath)) {
            return '';
        }

        $ext = strtolower((string) pathinfo($absPath, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif'], true)) {
            // mPDF handles PNG/JPG/GIF reliably; skip webp unless GD converts it to PNG data URI.
            if ($ext === 'webp' && function_exists('imagecreatefromwebp') && function_exists('imagepng')) {
                $im = @imagecreatefromwebp($absPath);
                if ($im) {
                    ob_start();
                    imagepng($im);
                    $pngBytes = ob_get_clean();
                    imagedestroy($im);
                    if ($pngBytes) {
                        return '<img src="data:image/png;base64,' . base64_encode($pngBytes) . '" style="max-height:42px;margin-bottom:6px;" alt="">';
                    }
                }
            }
            return '';
        }

        $src = $forPdf ? $absPath : ($this->esc($relPath));
        return '<img src="' . $this->esc($src) . '" style="max-height:42px;margin-bottom:6px;" alt="">';
    }

    protected function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
