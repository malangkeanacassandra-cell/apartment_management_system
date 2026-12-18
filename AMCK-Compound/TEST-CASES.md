# AMCK Compound - Test Cases

Fill the **Result** column with Pass / Fail while testing. "Today" below is the day you run the test.
Use two tenants with real email addresses you can open (for the email tests).

## T1 - Input limits
| # | Steps | Expected | Result |
|---|---|---|---|
| 1.1 | Units > Add Unit. Type unit number `1000` | Only 3 characters can be typed; a pattern error appears if 4 digits are pasted |  |
| 1.2 | Unit number `abc` or `101A` | Form error: digits only, 1 to 999 |  |
| 1.3 | Bedrooms `11`, then bathrooms `11`, floors `11` | Form error (maximum 10) |  |
| 1.4 | Direct API call: `POST units.php` with `{"number":"1000000","rent":5000}` | HTTP 400 "Unit number must be digits only, from 1 to 999" |  |
| 1.5 | Direct API call with `"bedrooms":11` | HTTP 400 "Bedrooms must be a whole number from 0 to 10." |  |
| 1.6 | Add unit `101`, bedrooms `2`, bathrooms `1`, rent `5000` | Unit is created |  |

## T2 - Add Unit and rent edit
| # | Steps | Expected | Result |
|---|---|---|---|
| 2.1 | Open Add Unit | No due date field and no occupancy field; rent amount is present |  |
| 2.2 | Save the new unit | It appears as **Vacant** with no due date |  |
| 2.3 | Rent & Payments (occupied unit) > Edit Rent | The form has only the rent amount |  |

## T3 - Due date logic
| # | Steps | Expected | Result |
|---|---|---|---|
| 3.1 | Add Tenant, choose vacant unit 101 | Due day field (1-31) is shown and required |  |
| 3.2 | Add Sophia with day `5` | Unit becomes Occupied; due date is the next 5th |  |
| 3.3 | Add Tenant, choose unit 101 again (Rich) | Due day field is hidden; the unit's due date is shown read-only |  |
| 3.4 | Add Rich | Rich inherits the 5th |  |
| 3.5 | Direct API: add a third tenant to unit 101 with `"dueDay":20` | Due day is ignored; still the 5th |  |
| 3.6 | Edit Rich: change due day to `10` (note "changes the due date for all tenants" is shown) | Sophia's due date also becomes the 10th |  |

## T4 - Payments: advance and shared status
| # | Steps | Expected | Result |
|---|---|---|---|
| 4.1 | Mark unit 101 as paid for the first time | Dialog says "Record Advance Payment" of P5,000 |  |
| 4.2 | Open Payment History | One row: type **Advance**, amount **P5,000** for rent P5,000 |  |
| 4.3 | Check Sophia and Rich | Both show **Paid** with the same due date |  |
| 4.4 | Add a third tenant to the paid unit | Shown as Paid until the same due date; no new payment row |  |
| 4.5 | Try to mark the paid unit as paid again (API or second tab) | Rejected: "already paid until ..." |  |
| 4.6 | Pay again after the due date | Type **Monthly** |  |
| 4.7 | Unit whose due date is today | Status **Pending**; the day after, **Overdue** |  |

## T5 - Branded emails
| # | Steps | Expected | Result |
|---|---|---|---|
| 5.1 | First payment (advance) on a unit with 2 tenants | **Both** tenants get a Welcome email: unit number, amount received, covered due date, next due date, profile link |  |
| 5.2 | Add a tenant to the already-paid unit | New tenant gets a Welcome email stating the unit is already paid, their due date, profile link; it does NOT say they paid |  |
| 5.3 | Add a tenant to a unit with no payment yet | No email now; they receive the welcome when the first payment is recorded |  |
| 5.4 | Second payment on the unit | Each tenant gets a **receipt** with the profile link |  |
| 5.5 | Look at every email | Pink header "AMCK Compound", footer "This email was sent by AMCK Compound's Apartment Management System. Please do not reply.", sender name "AMCK Compound" |  |
| 5.6 | Remove `BREVO_API_KEY` and mark a unit paid | Payment is still saved; a toast explains the email failed |  |

## T6 - Profile link
| # | Steps | Expected | Result |
|---|---|---|---|
| 6.1 | Units page / unit details | No "Generate Tenant Link" button anywhere |  |
| 6.2 | Open the link from an email in a private window (not logged in) | Page opens: unit, tenant names with mobile and email, rent, due date, status, payment history |  |
| 6.3 | Make a payment, then refresh the link | Page shows the new data (live) |  |
| 6.4 | Remove all tenants of the unit, reopen the old link | "Link not valid" |  |
| 6.5 | Change the token in the URL | "Link not valid" |  |

## T7 - Unit pictures
| # | Steps | Expected | Result |
|---|---|---|---|
| 7.1 | Add Unit with 3 large photos | Thumbnails with remove buttons are shown |  |
| 7.2 | Choose 11 pictures in total | Error message; the extra pictures are not added |  |
| 7.3 | Save with 10 pictures | Unit is created, then pictures upload one by one |  |
| 7.4 | Direct API: upload an 11th picture | HTTP 400 "at most 10 pictures" |  |
| 7.5 | Unit details | Slideshow with previous/next, dots and swipe on a phone |  |
| 7.6 | Unit with no pictures | Placeholder is shown |  |
| 7.7 | Edit Unit: remove one picture, add another | Changes are saved |  |
| 7.8 | Restart the Render service, reopen the unit | Pictures are still there |  |

## T8 - Share button
| # | Steps | Expected | Result |
|---|---|---|---|
| 8.1 | Unit details > Share | Link is copied |  |
| 8.2 | Open it in a private window | Slideshow, unit number, floors, bedrooms, bathrooms, notes, rent, Vacant/Occupied |  |
| 8.3 | Look at the page and its network responses | No tenant names, contacts, payments or due dates |  |

## T9 - Tenant history
| # | Steps | Expected | Result |
|---|---|---|---|
| 9.1 | Delete Sophia | She leaves the Tenants list |  |
| 9.2 | Unit details > Tenant History | Sophia appears with contact, moved-in and moved-out dates and her unit's payments during her stay |  |
| 9.3 | Delete the last tenant | Unit becomes Vacant; due date and Paid status are cleared |  |
| 9.4 | Add a new first tenant and pay | The new first payment is an **Advance** again |  |

## T10 - Delete confirmation for overdue tenants
| # | Steps | Expected | Result |
|---|---|---|---|
| 10.1 | Delete a tenant whose unit is Overdue | Dialog: "This tenant is overdue / has an outstanding balance. Are you sure you want to delete this tenant?" with the balance |  |
| 10.2 | Delete a tenant of a Paid unit | Normal confirmation |  |

## T11 - Password
| # | Steps | Expected | Result |
|---|---|---|---|
| 11.1 | Empty `landlord` table, open the site | Setup form (email, password, confirm) |  |
| 11.2 | Complete setup, log out, log in | Works; `amck123` does not work |  |
| 11.3 | Direct API: call `action=setup` again | HTTP 409 |  |
| 11.4 | Change Password (current, new, confirm) | Works; old password no longer works |  |
| 11.5 | Forgot password with the saved email | Branded email with a 6-digit code |  |
| 11.6 | Forgot password with a different email | Same generic message, no email sent |  |
| 11.7 | Enter a **wrong** code | "Invalid or expired code." |  |
| 11.8 | Wrong code 5 times, then the right one | Code is dead; request a new one |  |
| 11.9 | Wait more than 10 minutes, enter the code | "Invalid or expired code." |  |
| 11.10 | Correct code and new password | Password is reset; old password fails; the code cannot be reused |  |
| 11.11 | 5 wrong login passwords | Temporary lockout message |  |

## T12 - Jobs
| # | Steps | Expected | Result |
|---|---|---|---|
| 12.1 | Run `job=due` with `date` = the day before a unit's due date | Each tenant of that unit gets exactly one email |  |
| 12.2 | Run the same command again | Nobody gets a second email ("SKIP already reminded") |  |
| 12.3 | `job=due&dry_run=1` | Lists who would be emailed; nothing is sent; no log row is created |  |
| 12.4 | `job=overdue` for an overdue unit | Tenants get a notice; the landlord gets a summary; running again the same week sends nothing; 7 days later it sends again |  |
| 12.5 | `job=summary` | Landlord receives the report: collected, uncollected, overdue units with balance and days overdue, units due within 7 days, occupied and vacant counts |  |
| 12.6 | Compare the report with the Dashboard | Same totals |  |
| 12.7 | `SELECT * FROM job_runs` | One row per run, including dry runs |  |
| 12.8 | Call run.php with a wrong or missing key | HTTP 403 |  |

## T13 - Deployment
| # | Steps | Expected | Result |
|---|---|---|---|
| 13.1 | Run `schema.hosted.sql` on an empty database | All tables are created |  |
| 13.2 | Run `migrate-to-v2.sql` on an old database | Existing units, tenants and payments are kept; first payments become Advance |  |
| 13.3 | Deploy backend on Render and frontend on Vercel | Login, dashboard, emails and pictures work on the live sites |  |
