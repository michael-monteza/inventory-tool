# Phase 3 Prompt: JavaScript Frontend Handlers & UI Interactivity

Act as a Senior Frontend Developer. Based on our PHP controller and backend endpoints, write the frontend JavaScript logic (`asset_workflow.js`).

Requirements:
1. Use clean vanilla JavaScript (ES6+) with `async/await` and the Fetch API.
2. Implement dynamic form event listeners for:
   - Auto-fetching asset specs when an Asset Tag or Serial Number is selected.
   - Dynamic UI toggle switching between "Single Asset Turnover" and "Full Employee Offboarding Turnover".
   - Dynamically rendering hardware specification inputs (CPU, RAM, Storage, Accessories).
   - Dynamic form submission for Allocations, Transfers, Returns, Pull-Out Permits, and Disposals.
3. Upon successful transaction commit, handle the response by triggering a direct PDF download or opening the generated PDF stream in a new tab (`window.open(pdf_url, '_blank')`).
4. Include loading spinner logic and UI error alerts.
