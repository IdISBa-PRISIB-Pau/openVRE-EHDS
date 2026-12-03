// Run on existing deployments (init_documents only load on first DB creation):
//   mongosh "<uri>/<db>" mongodb/migrations/ehds-roles.js
const roles = [
  { _id: "ehds-data-holder", name: "ehds-data-holder", permissions: ["ReadFile", "UploadDataset"] },
  { _id: "ehds-hdab", name: "ehds-hdab", permissions: ["ReadFile", "DecideDataset", "DecidePermit", "ReviewOutput"] },
  { _id: "ehds-data-user", name: "ehds-data-user", permissions: ["DeleteFile", "EditFile", "MoveFile", "ReadFile", "RequestPermit", "RequestRelease"] },
];
roles.forEach(r => db.role_permissions.replaceOne({ _id: r._id }, r, { upsert: true }));

["ehds_datasets", "ehds_permits", "ehds_output_requests", "ehds_audit", "ehds_contexts"].forEach(c => {
  if (!db.getCollectionNames().includes(c)) db.createCollection(c);
});
db.ehds_permits.createIndex({ projectCode: 1, ownerInternalId: 1, status: 1 });
db.ehds_output_requests.createIndex({ permitId: 1, status: 1 });
db.ehds_audit.createIndex({ ts: -1 });
print("EHDS roles and collections ready");

// EHDS data categories (Art. 51), offered in the holder's data type dropdown
const ehdsDataTypes = [{"_id": "clinical_data", "name": "clinical_data", "formats": ["CSV", "TSV", "JSON", "TXT"]}, {"_id": "personal_data", "name": "personal_data", "formats": ["CSV", "TSV", "JSON", "TXT"]}, {"_id": "laboratory_data", "name": "laboratory_data", "formats": ["CSV", "TSV", "JSON", "TXT"]}, {"_id": "clinical_imaging", "name": "clinical_imaging", "formats": ["DIR", "TAR"]}, {"_id": "genetic_data", "name": "genetic_data", "formats": ["CSV", "TSV", "TXT", "TAR"]}, {"_id": "health_registry_data", "name": "health_registry_data", "formats": ["CSV", "TSV", "JSON", "TXT"]}];
ehdsDataTypes.forEach(t => db.data_types.updateOne({ _id: t._id }, { $setOnInsert: t }, { upsert: true }));
