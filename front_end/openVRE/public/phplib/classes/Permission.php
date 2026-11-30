<?php

namespace OpenVRE;


enum Permission: string
{
    case DeleteFile = "DeleteFile";
    case DownloadFile = "DownloadFile";
    case EditFile = "EditFile";
    case MoveFile = "MoveFile";
    case ReadFile = "ReadFile";

    // EHDS (Regulation (EU) 2025/327) secondary-use permissions
    case UploadDataset = "UploadDataset";
    case DecideDataset = "DecideDataset";
    case RequestPermit = "RequestPermit";
    case DecidePermit = "DecidePermit";
    case RequestRelease = "RequestRelease";
    case ReviewOutput = "ReviewOutput";
}
