# Administration and permissions guide

Generated from `database/seeders/RolesAndPermissionsSeeder.php` on 2026-12-09. Regenerate after changing roles so this guide stays accurate.

## How access works

- **Permissions** decide what a person may do (for example `boq.approve`). Roles are named sets of permissions.
- **Project access** decides which projects they see: organisation administrators see every project in the organisation; everyone else sees only projects they are assigned to (Project Assignments page). BOQs, follow-ups, comments and the Today list follow the same rule.
- **Organisations are isolated**: nobody sees another organisation's projects, BOQs, prices marked "My organisation", comments or activity.
- **Super Admin** has every permission and the Administration menu (plans, payment gateways, AI providers, users).

## Roles

- **Super Admin** (`super-admin`): Full system access. All permissions.
- **Administrator** (`administrator`): Organisation administrator with broad management access. 47 permissions.
- **Project Manager** (`project-manager`): Manages projects and BOQs. 18 permissions.
- **Quantity Surveyor** (`quantity-surveyor`): Reviews and prices BOQ items. 19 permissions.
- **Site Engineer** (`site-engineer`): Views projects and BOQs on site. 6 permissions.
- **Civil Engineer** (`civil-engineer`): Views and reviews civil works projects. 6 permissions.
- **Procurement Officer** (`procurement-officer`): Manages suppliers and quotations. 13 permissions.
- **Finance** (`finance`): Manages payments and invoices. 13 permissions.
- **Contractor** (`contractor`): Views assigned projects and BOQs. 4 permissions.
- **Consultant** (`consultant`): Views projects and provides review. 4 permissions.
- **Client** (`client`): Views their projects and reports. 4 permissions.
- **User** (`user`): Standard customer account: own projects and BOQs, price lists and subscription. 9 permissions.
- **Translator** (`translator`): Reviews and edits translations. 3 permissions.
- **Language Administrator** (`language-administrator`): Manages languages and translations. 4 permissions.
- **Billing Administrator** (`billing-administrator`): Manages billing, invoices and payments. 10 permissions.
- **Subscription Manager** (`subscription-manager`): Manages subscriptions and plans. 6 permissions.

## Permission matrix

Super Admin has every permission and is not shown. ✓ = granted.

| Permission | Administrator | Project Manager | Quantity Surveyor | Site Engineer | Civil Engineer | Procurement Officer | Finance | Contractor | Consultant | Client | User | Translator | Language Administrator | Billing Administrator | Subscription Manager |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| **dashboard** | | | | | | | | | | | | | | | |
| View Dashboard (`dashboard.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  |  |  |
| **projects** | | | | | | | | | | | | | | | |
| View Projects (`projects.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  |  |  |
| Create Projects (`projects.create`) | ✓ | ✓ |  |  |  |  |  |  |  |  | ✓ |  |  |  |  |
| Edit Projects (`projects.edit`) | ✓ | ✓ |  |  |  |  |  |  |  |  | ✓ |  |  |  |  |
| Delete Projects (`projects.delete`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| **boq** | | | | | | | | | | | | | | | |
| View BOQs (`boq.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  |  |
| Create BOQs (`boq.create`) | ✓ | ✓ |  |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| Edit BOQs (`boq.edit`) | ✓ | ✓ | ✓ |  |  | ✓ |  |  |  |  | ✓ |  |  |  |  |
| Delete BOQs (`boq.delete`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Upload BOQs (`boq.upload`) | ✓ | ✓ |  |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| Approve BOQs (`boq.approve`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| **ai** | | | | | | | | | | | | | | | |
| Use AI Extraction (`ai.boq.extraction`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| Use AI Pricing (`ai.pricing.analysis`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| Use AI Translation (`ai.translation`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| **rates** | | | | | | | | | | | | | | | |
| View Rate Library (`rates.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |
| Manage Rate Library (`rates.manage`) | ✓ |  | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| View Hardware Prices (`hardware-prices.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  |  | ✓ |  |  |  |  |
| Manage Hardware Prices (`hardware-prices.manage`) | ✓ |  | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| **suppliers** | | | | | | | | | | | | | | | |
| View Suppliers (`suppliers.view`) | ✓ |  | ✓ |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| Manage Suppliers (`suppliers.manage`) | ✓ |  |  |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| **quotations** | | | | | | | | | | | | | | | |
| View Quotations (`quotations.view`) | ✓ |  | ✓ |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| Manage Quotations (`quotations.manage`) | ✓ |  | ✓ |  |  | ✓ |  |  |  |  |  |  |  |  |  |
| **reports** | | | | | | | | | | | | | | | |
| View Reports (`reports.view`) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |  |  | ✓ | ✓ |
| Export Reports (`reports.export`) | ✓ | ✓ | ✓ |  |  |  | ✓ |  |  |  |  |  |  | ✓ |  |
| **approvals** | | | | | | | | | | | | | | | |
| View Approvals (`approvals.view`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| Approve Requests (`approvals.approve`) | ✓ | ✓ | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |
| **subscriptions** | | | | | | | | | | | | | | | |
| View Subscriptions (`subscriptions.view`) | ✓ |  |  |  |  |  | ✓ |  |  |  | ✓ |  |  | ✓ | ✓ |
| Manage Subscriptions (`subscriptions.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  | ✓ | ✓ |
| **payments** | | | | | | | | | | | | | | | |
| View Payments (`payments.view`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ |  |
| Process Payments (`payments.process`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ |  |
| **invoices** | | | | | | | | | | | | | | | |
| View Invoices (`invoices.view`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ |  |
| Manage Invoices (`invoices.manage`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ |  |
| **topups** | | | | | | | | | | | | | | | |
| View Top-ups (`topups.view`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ | ✓ |
| Purchase Top-ups (`topups.purchase`) | ✓ |  |  |  |  |  | ✓ |  |  |  |  |  |  | ✓ | ✓ |
| **translations** | | | | | | | | | | | | | | | |
| View Translations (`translations.view`) | ✓ |  |  |  |  |  |  |  |  |  |  | ✓ | ✓ |  |  |
| Edit Translations (`translations.edit`) | ✓ |  |  |  |  |  |  |  |  |  |  | ✓ | ✓ |  |  |
| Publish Translations (`translations.publish`) | ✓ |  |  |  |  |  |  |  |  |  |  |  | ✓ |  |  |
| **settings** | | | | | | | | | | | | | | | |
| Manage Settings (`settings.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Plans (`plans.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  | ✓ |
| Manage Features (`features.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Versions (`versions.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Gateways (`gateways.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Roles (`roles.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Users (`users.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Organisations (`organisations.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |
| Manage Languages (`languages.manage`) | ✓ |  |  |  |  |  |  |  |  |  |  |  | ✓ |  |  |
| View Audit Logs (`audit.view`) | ✓ |  |  |  |  |  |  |  |  |  |  |  |  |  |  |

## Who may do what with the newer features

| Action | Who |
|---|---|
| See the Today list | Everyone; entries depend on projects.view, boq.view and hardware-prices.view |
| Dismiss or defer a Today entry | Anyone, for their own dashboard only |
| Add, reassign or delete a follow-up | People with projects.edit on the project; the creator may edit or delete their own |
| Mark a follow-up done | The assignee, the creator, or anyone with projects.edit |
| Comment and @mention | Anyone who can open the project; only project members can be mentioned |
| Request rate clarification, adjust rates in bulk, create a BOQ revision | boq.edit (and edit access to the BOQ) |
| Approve rates | boq.approve |
| Mark AI-collected prices reviewed, import price CSV | Price managers (hardware-prices.manage) |
| Project summary and Actions & deadlines reports | reports.view and projects.view |
| Adoption report | reports.view and an administrator role |
