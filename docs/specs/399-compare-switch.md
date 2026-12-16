# 399 An off switch for the order-encode compare jobs

The compare jobs' queries held the live database for minutes and made every page time out. Add app_settings
`order_encode.compare_enabled` (default on) and `order-encode:compare-switch on|off|status`; when off,
order-encode:compare and order-encode:compare-final do nothing. Investigate (report only) why their queries are slow and
propose the fix.

Stories:

- S-399.1 default on: both commands behave exactly as before.
- S-399.2 off: both exit 0, print the message, run no order_encodes query.
- S-399.3 the switch command flips and reports the state.

Risk: low (a guard before existing work). Way back: switch on.
