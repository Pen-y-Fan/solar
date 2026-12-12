# Solar

## Tariff

I have changed tariff on Monday 9th Nov  And need to change the strategy to match the current tariff.
We should already have a similar tariff information from several years ago.

The new tariff is:

Octopus Flux Export rates
| Period | Price (p/kWh, excl. VAT) |
| :--- | :--- |
| Standard rate: | 11.10p/kWh              |
| Peak rate (16:00 - 19:00): | 30.26p/kWh |
| Flux rate (02:00 - 05:00): | 4.71p/kWh |

Octopus Flux Import rates
| Period | Price (p/kWh, inc. VAT if applicable) |
| :--- | :--- |
| Standard rate:  | 26.73p/kWh |
| Peak rate (16:00 - 19:00):  | 37.33p/kWh |
| Flux rate (02:00 - 05:00):  | 16.14p/kWh |

One solution could be to hard code the value. The better would be to download the current tariff from Octopus, we already have an API key.

Investigate available Octopus APIs and how to find the current tariff, then how to fetch the current tariff data. The current tariff is variable, in is likely to increase in January, so fetching daily would be enough.

We can store the history in the database, if required.

Get the developer api endpoints <https://developer.oegb-kraken.energy/guides/rest/api-endpoints/>

We have an accounts action `app/Domain/Energy/Actions/Account` which may help us fetch or identify the current tariff data.

——

## Octopus energy new endpoints

Octopus energy have new url for their Octopus API endpoints <https://developer.oegb-kraken.energy/guides/rest/api-endpoints/> we will need to update the Octopus API endpoints. e.g. accounts:

- Was: <https://api.octopus.energy/v1/accounts/>
- Now: <https://api.oegb-kraken.energy/v1/accounts/>

——

## Battery cost

I want the strategy to factor in the efficiency of the battery charge and discharge, allow 20% (x1.2)

Consider the 'current' storage cost of the battery. e.g. if 5WKH is filled @ 6.14p/kWh in the night 2-5pm x 1.2 the average cost is 5*16.14*1.2=96.84p (average per KH = 96.84/5 = 19.368p/wkh) , then we use 2WKH of the battery, in the day when the import cost is 26.73p, so we are saving 7.662p.kwh, there is no PV so we top up the battery before 5PM 2*26.73*1.2=64.152. Therefore, the average cost to use the battery after 5pm is 3wk stored @ 19.368 *3 + 2 kw top up @26.73 * 1.2 efficiency = 2*26.73*1.2 = 64.152. The average or medium is now 3wk @ 19.368 + 2wk @ 32.076/kw , we will still save money then the peek rate is 37.33.

When topping up the battery @ 2am, reset any average cost to the current Flux rate x 1.2 (i.e. 19.368), to avoid repeatedly rounding up every day. Based on the 10% remaining

When we top up using PV, the average should be reduced

e.g.  using the above scenario we top up the battery using the cheap rate then use 2 kW and top up the 2 kW using PV then the average is (3×19.368+0)÷5

----

## Strategy

The new battery average storage cost should be used when calculating the strategy cost.

Strategy starts at 4 pm (16:00) and finishes at 15:59 (48 half hour intervals). Each strategy slot is stored as a 30-minute interval in the database

Additional column maybe required in the table to store the average, this will allow stating the next strategy cycle (16:00 - 16:30) with the average from the end of the previous strategy cycle (15:30).

—-

## Regular cron jobs to fetch Solcast data.

Remove all code to fetch Solcast data when loading Solcast charts, trigger the command.

I would like to expand the cron job in the future to schedule other command, e.g. Solis daily,

Document how to call the command using the current Dr container and how to monitor and if required restart. If possible, (I'm not sure if this is possible) have a restart header Action in the front end app.

——

## New Cost page

The cost per day for a given month.

I would like to see a new page so I can see cost per month for each day. The chart should show import cost positive (red) and export cost negative with a line (green) each have fill showing.

A header action or table action should be able to show the data for a previous month. The default page should show the current month. Previous months should be a select, upto 1 year in descending order e.g. November 2026, October 2026, September 2026, etc. I would recommend a key of mm-yyyy, e.g. 11–2026, 10–2026, etc. for the select key.

Info: The strategy page gives the cost per day, from 16:00 to 15:59.

——

## Inverter action button

‘Fetch Inverter Data’ header action, the date in the notification is the wrong formate.
Uri: `/energy/inverters`
Example confirmation message

```text
Fetching Inverter Data
Data for 2026-11-14 has been requested.
```

The date should be UK formate dd-mm-yyyy

‘Fetch Inverter Data’ header action dynamic date

When clicked, the date picker defaults to yesterday. If yesterday’s data has been
fetched, then default to today.

----

## Testing

All tests `composer all` should be passing.
