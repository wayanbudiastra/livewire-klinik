
endpoint : Observation - TD Sistolik 

POST : {{base_url}}/Observation

body->raw

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8480-6",
                "display": "Systolic blood pressure"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 133,
        "unit": "mm[Hg]",
        "system": "http://unitsofmeasure.org",
        "code": "mm[Hg]"
    }
}


endpoint : Observation - TD Diastolik 

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8462-4",
                "display": "Diastolic blood pressure"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 60,
        "unit": "mm[Hg]",
        "system": "http://unitsofmeasure.org",
        "code": "mm[Hg]"
    }
}

endpoint : Observation - Suhu Tubuh

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8310-5",
                "display": "Body temperature"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 38.8,
        "unit": "Cel",
        "system": "http://unitsofmeasure.org",
        "code": "Cel"
    }
}


endpoint : Observation - Denyut Jantung

POST : {{base_url}}/Observation


{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8867-4",
                "display": "Heart rate"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 80,
        "unit": "{beats}/min",
        "system": "http://unitsofmeasure.org",
        "code": "{beats}/min"
    }
}

endpoint : Observation - Pernapasan

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "9279-1",
                "display": "Respiratory rate"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 22,
        "unit": "breaths/min",
        "system": "http://unitsofmeasure.org",
        "code": "/min"
    }
}

endpoint : Observation - Tingkat Kesadaran

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "67775-7",
                "display": "Level of responsiveness"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueCodeableConcept" :{
        "coding":[
            {
                "system": "http://snomed.info/sct",
                "code": "248234008",
                "display": "Mentally alert"
            }
        ]
    }
}

endpoint : Observation - Tinggi Badan

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8302-2",
                "display": "Body height"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 145,
        "unit": "cm",
        "system": "http://unitsofmeasure.org",
        "code": "cm"
    }
}

endpoint : Observation - Tinggi Badan

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "29463-7",
                "display": "Body weight"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 45,
        "unit": "kg",
        "system": "http://unitsofmeasure.org",
        "code": "kg"
    }
}

endpoint : Observation - Luas Permukaan Tubuh untuk anak - anak

POST : {{base_url}}/Observation

{
    "resourceType": "Observation",
    "status": "final",
    "category": [
        {
            "coding": [
                {
                    "system": "http://terminology.hl7.org/CodeSystem/observation-category",
                    "code": "vital-signs",
                    "display": "Vital Signs"
                }
            ]
        }
    ],
    "code": {
        "coding": [
            {
                "system": "http://loinc.org",
                "code": "8277-6",
                "display": "Body surface area"
            }
        ]
    },
    "subject": {
        "reference": "Patient/{{Patient_id}}",
        "display": "{{Patient_Name}}"
    },
    "encounter": {
        "reference": "Encounter/{{Encounter_id}}"
    },
    "effectiveDateTime": "2023-06-04T05:55:00+00:00",
    "issued": "2023-06-04T05:55:00+00:00",
    "performer": [
        {
            "reference": "Practitioner/{{Practitioner_id}}",
            "display": "{{Practitioner_Name}}"
        }
    ],
    "valueQuantity": {
        "value": 1.35,
        "unit": "m2",
        "system": "http://unitsofmeasure.org",
        "code": "m2"
    }
}