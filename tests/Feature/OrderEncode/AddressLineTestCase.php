<?php

namespace Tests\Feature\OrderEncode;

/**
 * Spec 322: ang Address Line 1 ay isinusulat at sinusuri ng malakas na model (ang model ni Astra). Ang fake na OpenAI ay ang
 * AddressLineFakes; ang encode ay ang tunay na Runner at FlowEngine ng UploadEncodeTestCase.
 */
abstract class AddressLineTestCase extends UploadEncodeTestCase
{
    use AddressLineFakes;

    /** Ang mga mensahe ng customer na may kalye, purok at landmark (Bungad, Quezon City). */
    protected const CHAT = "Hi po, order ko 2 pcs\nBlk 5 Lot 3 Mabini St, Purok 2, Bungad, Quezon City, malapit sa chapel";

    /** Ang form ng Bungad na walang Address (ang malakas na model ang kukuha sa chat). */
    protected const FORM = "- Name: Ana Cruz\n- Phone Number: 09171234567\n- Province: Metro Manila\n- City: Quezon City\n- Brgy: Bungad\n- Address:";
}
