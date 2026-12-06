# Phase 4 Prompt: Branded PDF Template (HTML/CSS Layout)

Act as a Frontend Developer and Graphic Designer. Generate the print-ready HTML/CSS template (`pdf_turnover_template.php`) that will be compiled by the server-side PDF generator (Dompdf / mPDF).

Requirements:
1. Follow the company branding guidelines:
   - Primary Accent: Navy `#1E293B`
   - Secondary Accent: Corporate Blue `#2563EB`
   - Backgrounds: `#F8FAFC`
2. Define a CSS stylesheet optimized for PDF rendering:
   ```css
   @page { size: A4 portrait; margin: 12mm; }
   body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 11px; color: #1e293b; }
   ```
3. Include structural layout blocks:
   - Corporate Header with logo placeholder, company details, form title, document code, and date.
   - Employee / Custodian Info Block (Name, Employee ID, Department).
   - Asset Specification Table (Asset Tag, Brand/Model, Serial Number, CPU, RAM, Storage, Condition, Accessories).
   - Physical Turnover Inspection Checklist Grid (Display, Keyboard/Chassis, Ports, Power Adapter, Data Wipe Status).
   - Legal HR Compliance & Accountability Clause:
     *"I acknowledge that the information provided is accurate and that equipment returned or assigned has been inspected according to company policy..."*
   - Multi-Signature Matrix with designated lines for: Recipient/Employee, IT Officer, HR Approver, and Gate Security Officer.
