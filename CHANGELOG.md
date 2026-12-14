# Changelog

## Version 1.1.5

- Fixed split orders (admin and checkout) getting the store default currency instead of the source order currency (e.g. 12 EUR became 12 PLN); tax mode (prices include tax) is copied as well

## Version 1.1.4

- Split option (and doubled shipping) is not offered at checkout when every product in the cart is missing in stock - the split would leave the original order with shipping only. Missing stock labels are still shown
- Checkout split is skipped when every order item is missing in stock

## Version 1.1.3

- Fixed source order total not being recalculated after a partial item split in the admin panel (item was changed on a copy loaded from the database instead of the order instance)

## Version 1.1.2

- Fixed admin split failing with "-1" response: the meta box form duplicated the meta box wrapper ID, so the script read the nonce and order ID from the wrong element

## Version 1.1.1

- Admin split meta box shows quantity available for the order instead of negative shop stock (shop stock shown below when it differs)

## Version 1.1.0

- Added manual order splitting in the admin panel ("Podziel zamówienie" meta box): whole or partial item quantities, prefilled with quantity missing in stock, optional shipping cost, status and note for the new order
- Admin order view lists all related split orders (source and every split-out order)
- Added notice under the checkout split checkbox explaining that without splitting the order waits for all products
- Cart and checkout items that are out of stock are marked with "Brak na stanie – oczekuje na dostawę" label
- Extracted shared splitting logic into `Splitter` class
- Fixed stock checks for variable products (variation stock is used instead of parent product)
- Fixed split order losing product variation
- Fixed products with stock exactly equal to the ordered quantity being treated as missing
- Fixed stock reduction meta when moving items between orders
- Added nonce verification to split shipping AJAX request

## Version 1.0.2

- Fixed split order handling for proforma payments and order received page

## Version 1.0.1

- Fixed issue where products with stock quantity less than or equal to the cart item quantity were not being split

## Version 1.0

- Added option to split order based on product stock availability