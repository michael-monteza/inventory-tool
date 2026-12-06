# Phase 5 Prompt: PDF Engine Compiler & Output Handler

Act as a Senior PHP Developer specializing in document rendering engines. Write the complete PHP PDF compilation script (`PdfGenerator.php`).

Requirements:
1. Integrate a PHP PDF generation library (such as Dompdf or mPDF).
2. Create a class `PdfGenerator` that accepts transaction data and loads `pdf_turnover_template.php`.
3. Render the dynamic PHP/HTML view into a valid PDF binary buffer.
4. Set required HTTP response headers to deliver the file directly to the browser:
   ```php
   header('Content-Type: application/pdf');
   header('Content-Disposition: inline; filename="' . $filename . '.pdf"');
   ```
5. Handle output streams for both direct inline viewing in the browser tab and attachment downloading (`Content-Disposition: attachment`).
