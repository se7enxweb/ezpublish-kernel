<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

// Written by the kernel of Exponential 6 on the database of a new installation, for two extra languages
return [
    'ezcobj_state' => [
        ['default_language_id' => 2, 'group_id' => 700001, 'id' => 700001, 'identifier' => 'open', 'language_mask' => 3, 'priority' => 0],
    ],
    'ezcobj_state_group' => [
        ['default_language_id' => 2, 'id' => 700001, 'identifier' => 'review', 'language_mask' => 3],
    ],
    'ezcobj_state_group_language' => [
        ['contentobject_state_group_id' => 700001, 'description' => 'About Review', 'language_id' => 3, 'name' => 'Review', 'real_language_id' => 2],
    ],
    'ezcobj_state_language' => [
        ['contentobject_state_id' => 700001, 'description' => 'About Open', 'language_id' => 3, 'name' => 'Open'],
    ],
    'ezcontent_language' => [
        ['disabled' => 0, 'id' => 4, 'locale' => 'ger-DE', 'name' => 'German'],
    ],
    'ezcontentobject' => [
        ['contentclass_id' => 1, 'current_version' => 2, 'id' => 700001, 'initial_language_id' => 2, 'language_mask' => 3, 'modified' => 1798607489, 'name' => 'Hello', 'owner_id' => 14, 'published' => 1798607489, 'remote_id' => 'f6a6893b9d56e44697bac00fdab91499', 'section_id' => 1, 'status' => 1],
        ['contentclass_id' => 1, 'current_version' => 2, 'id' => 700002, 'initial_language_id' => 2, 'language_mask' => 3, 'modified' => 1798607489, 'name' => 'Import', 'owner_id' => 14, 'published' => 1798607489, 'remote_id' => 'a6e236ace4da159171117771becf5545', 'section_id' => 1, 'status' => 1],
    ],
    'ezcontentobject_attribute' => [
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Hello', 'data_type_string' => 'ezstring', 'id' => 186, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => 'hello', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 187, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 188, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 189, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 158, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 190, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Hoi', 'data_type_string' => 'ezstring', 'id' => 191, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => 'hoi', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 192, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 193, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 194, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 195, 'contentclassattribute_id' => 158, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 195, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Hello', 'data_type_string' => 'ezstring', 'id' => 186, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => 'hello', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 187, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 188, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 189, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 195, 'contentclassattribute_id' => 158, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 190, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Ciao', 'data_type_string' => 'ezstring', 'id' => 196, 'language_code' => 'ita-IT', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => 'ciao', 'version' => 3],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 197, 'language_code' => 'ita-IT', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 3],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 198, 'language_code' => 'ita-IT', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 3],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 199, 'language_code' => 'ita-IT', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 3],
        ['attribute_original_id' => 195, 'contentclassattribute_id' => 158, 'contentobject_id' => 700001, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 200, 'language_code' => 'ita-IT', 'language_id' => 0, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 3],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Import', 'data_type_string' => 'ezstring', 'id' => 201, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => 'import', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 202, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 203, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 204, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 158, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 205, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 1],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Importiert', 'data_type_string' => 'ezstring', 'id' => 206, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => 'importiert', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 207, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 208, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 209, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 210, 'contentclassattribute_id' => 158, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 210, 'language_code' => 'gsw-CH', 'language_id' => 0, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 4, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => 'Import', 'data_type_string' => 'ezstring', 'id' => 201, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => 'import', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 155, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => null, 'data_text' => '', 'data_type_string' => 'ezstring', 'id' => 202, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 119, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 203, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 0, 'contentclassattribute_id' => 156, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1045487555, 'data_text' => '<?xml version="1.0" encoding="utf-8"?>
<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/"/>
', 'data_type_string' => 'ezxmltext', 'id' => 204, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 0, 'sort_key_string' => '', 'version' => 2],
        ['attribute_original_id' => 210, 'contentclassattribute_id' => 158, 'contentobject_id' => 700002, 'data_float' => 0, 'data_int' => 1, 'data_text' => '', 'data_type_string' => 'ezboolean', 'id' => 205, 'language_code' => 'eng-US', 'language_id' => 3, 'sort_key_int' => 1, 'sort_key_string' => '', 'version' => 2],
    ],
    'ezcontentobject_name' => [
        ['content_translation' => 'eng-US', 'content_version' => 1, 'contentobject_id' => 700001, 'language_id' => 3, 'name' => 'Hello', 'real_translation' => 'eng-US'],
        ['content_translation' => 'eng-US', 'content_version' => 2, 'contentobject_id' => 700001, 'language_id' => 3, 'name' => 'Hello', 'real_translation' => 'eng-US'],
        ['content_translation' => 'gsw-CH', 'content_version' => 2, 'contentobject_id' => 700001, 'language_id' => 0, 'name' => 'Hoi', 'real_translation' => 'gsw-CH'],
        ['content_translation' => 'eng-US', 'content_version' => 1, 'contentobject_id' => 700002, 'language_id' => 3, 'name' => 'Import', 'real_translation' => 'eng-US'],
        ['content_translation' => 'eng-US', 'content_version' => 2, 'contentobject_id' => 700002, 'language_id' => 3, 'name' => 'Import', 'real_translation' => 'eng-US'],
        ['content_translation' => 'gsw-CH', 'content_version' => 2, 'contentobject_id' => 700002, 'language_id' => 0, 'name' => 'Importiert', 'real_translation' => 'gsw-CH'],
    ],
    'ezcontentobject_version' => [
        ['contentobject_id' => 700001, 'created' => 1798607489, 'creator_id' => 14, 'id' => 700001, 'initial_language_id' => 2, 'language_mask' => 3, 'modified' => 1798607489, 'status' => 1, 'user_id' => 0, 'version' => 1, 'workflow_event_pos' => 0],
        ['contentobject_id' => 700001, 'created' => 1798607489, 'creator_id' => 10, 'id' => 700002, 'initial_language_id' => 2, 'language_mask' => 3, 'modified' => 1798607489, 'status' => 1, 'user_id' => 0, 'version' => 2, 'workflow_event_pos' => 0],
        ['contentobject_id' => 700001, 'created' => 1798607489, 'creator_id' => 10, 'id' => 700003, 'initial_language_id' => 2, 'language_mask' => 1, 'modified' => 1798607489, 'status' => 0, 'user_id' => 0, 'version' => 3, 'workflow_event_pos' => 0],
        ['contentobject_id' => 700002, 'created' => 1798607489, 'creator_id' => 14, 'id' => 700004, 'initial_language_id' => 2, 'language_mask' => 3, 'modified' => 1798607489, 'status' => 1, 'user_id' => 0, 'version' => 1, 'workflow_event_pos' => 0],
        ['contentobject_id' => 700002, 'created' => 1798607489, 'creator_id' => 10, 'id' => 700005, 'initial_language_id' => 1000000001, 'language_mask' => 3, 'modified' => 1798607489, 'status' => 1, 'user_id' => 0, 'version' => 2, 'workflow_event_pos' => 0],
    ],
    'ezsite_data' => [
        ['name' => 'exp-extra-languages', 'value' => 'enabled'],
        ['name' => 'exp-extra-languages-last-id', 'value' => '1000000003'],
    ],
    'exp_language' => [
        ['disabled' => 0, 'id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'gsw-CH'],
        ['disabled' => 0, 'id' => 1000000003, 'locale' => 'ita-IT', 'name' => 'ita-IT'],
    ],
    'exp_content_translation' => [
        ['contentobject_id' => 700001, 'is_edited' => 1, 'language_id' => 1000000001, 'version' => 2],
        ['contentobject_id' => 700001, 'is_edited' => 1, 'language_id' => 1000000003, 'version' => 3],
        ['contentobject_id' => 700002, 'is_edited' => 1, 'language_id' => 1000000001, 'version' => 2],
    ],
    'exp_class_translation' => [
        ['contentclass_id' => 1, 'contentclass_version' => 0, 'language_id' => 1000000001, 'name' => 'Ordner uf Schwiizerdütsch'],
    ],
    'exp_state_translation' => [
        ['description' => 'About Prüefig', 'language_id' => 1000000001, 'name' => 'Prüefig', 'owner_id' => 700001, 'owner_type' => 2],
        ['description' => 'About Offe', 'language_id' => 1000000001, 'name' => 'Offe', 'owner_id' => 700001, 'owner_type' => 1],
    ],
];
