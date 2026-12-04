#!/usr/bin/env python3
"""
FactScan AI - Advanced Multi-Branch Ensemble Model Trainer
Combines Word N-Grams, Character N-Grams, and Deep Linguistic Feature Extraction
with an Ensemble of Calibrated LinearSVC, Logistic Regression, and Complement Naive Bayes.
"""

import os
import sys
import argparse
import joblib
import pandas as pd
import numpy as np

import json
from sklearn.model_selection import train_test_split, StratifiedKFold, cross_val_score
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.pipeline import FeatureUnion, Pipeline
from sklearn.linear_model import LogisticRegression, SGDClassifier
from sklearn.svm import LinearSVC
from sklearn.calibration import CalibratedClassifierCV
from sklearn.naive_bayes import ComplementNB
from sklearn.ensemble import VotingClassifier
from sklearn.metrics import (
    classification_report,
    accuracy_score,
    roc_auc_score,
    confusion_matrix,
    f1_score,
    precision_score,
    recall_score,
    brier_score_loss
)

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
if BASE_DIR not in sys.path:
    sys.path.insert(0, BASE_DIR)

from features import LinguisticFeatureExtractor

DATA_DIR = os.path.join(BASE_DIR, "data")
MODEL_DIR = os.path.join(BASE_DIR, "model")

os.makedirs(MODEL_DIR, exist_ok=True)

def parse_args():
    parser = argparse.ArgumentParser(description="Train FactScan AI Advanced Model")
    parser.add_argument(
        "--data",
        type=str,
        default=os.path.join(DATA_DIR, "large_news_dataset.csv"),
        help="Path to training CSV dataset"
    )
    parser.add_argument(
        "--output_dir",
        type=str,
        default=MODEL_DIR,
        help="Directory to save model pipeline"
    )
    return parser.parse_args()

def _standardize_dataframe(df, filename_hint=""):
    """Normalize ISOT, WELFake, LIAR, and standard CSV/TSV datasets to ['combined_text', 'label'] (0=Fake, 1=Real)."""
    fname = os.path.basename(filename_hint).lower()

    # Handle LIAR TSV (no header: col 1 = label, col 2 = statement)
    if filename_hint.lower().endswith(".tsv") and "label" not in df.columns and "statement" not in df.columns and len(df.columns) >= 3:
        raw_labels = df.iloc[:, 1].astype(str).str.strip().str.lower()
        raw_text = df.iloc[:, 2].fillna("").astype(str)
        # Include speaker/context columns if available
        if len(df.columns) >= 4:
            raw_text = raw_text + " " + df.iloc[:, 3].fillna("").astype(str)
        liar_map = {
            "true": 1, "mostly-true": 1, "half-true": 1,
            "false": 0, "barely-true": 0, "pants-fire": 0
        }
        mapped = raw_labels.map(liar_map)
        out = pd.DataFrame({"text": raw_text, "label": mapped}).dropna()
        out["label"] = out["label"].astype(int)
        return out[["text", "label"]]

    # Handle ISOT True.csv / Fake.csv (no label column, determined by filename)
    label_col = None
    for candidate in ["label", "is_real", "verdict", "target", "class"]:
        if candidate in df.columns:
            label_col = candidate
            break

    if label_col is None:
        if "true" in fname or "real" in fname:
            df["label"] = 1
            label_col = "label"
        elif "fake" in fname or "hoax" in fname:
            df["label"] = 0
            label_col = "label"
        else:
            raise ValueError(f"Could not find label column in {filename_hint}. Available: {list(df.columns)}")

    text_col = None
    for candidate in ["text", "claim", "statement", "headline", "content"]:
        if candidate in df.columns:
            text_col = candidate
            break

    if "title" in df.columns and text_col and text_col != "title":
        df["unified_text"] = df["title"].fillna("").astype(str) + " " + df[text_col].fillna("").astype(str)
        text_col = "unified_text"
    elif not text_col and "title" in df.columns:
        text_col = "title"

    if not text_col:
        raise ValueError(f"Could not find a valid text column in {filename_hint}. Available: {list(df.columns)}")

    df = df[[text_col, label_col]].dropna().rename(columns={text_col: "text", label_col: "label"})
    if df["label"].dtype == object:
        df["label"] = df["label"].astype(str).str.strip().str.upper()
        df["label"] = df["label"].map({
            "TRUE": 1, "REAL": 1, "1": 1, "MOSTLY-TRUE": 1, "HALF-TRUE": 1,
            "FALSE": 0, "FAKE": 0, "0": 0, "BARELY-TRUE": 0, "PANTS-FIRE": 0
        }).dropna()
        df = df.dropna(subset=["label"])
    df["label"] = df["label"].astype(int)
    df["text"] = df["text"].astype(str).str.strip()
    df = df[df["text"].str.len() > 5]
    return df[["text", "label"]]


def load_dataset(file_path):
    print(f"[*] Loading training corpus from: {file_path}")
    candidate_paths = []

    # Support comma-separated paths in --data
    for p in str(file_path).split(","):
        p = p.strip()
        if p and os.path.exists(p):
            candidate_paths.append(os.path.abspath(p))

    if not candidate_paths:
        raise FileNotFoundError(f"Dataset file not found: {file_path}")

    # Auto-discover additional global datasets in ml/data/ (ISOT, WELFake, LIAR, sample_dataset.csv)
    known_global_files = [
        "large_news_dataset.csv",
        "sample_dataset.csv",
        "True.csv",
        "Fake.csv",
        "WELFake_Dataset.csv",
        "welfake.csv",
        "train.tsv",
        "valid.tsv",
        "test.tsv",
        "liar_train.tsv",
    ]
    for gf in known_global_files:
        full_gf = os.path.abspath(os.path.join(DATA_DIR, gf))
        if os.path.exists(full_gf) and full_gf not in candidate_paths:
            candidate_paths.append(full_gf)

    frames = []
    for path in candidate_paths:
        try:
            if path.lower().endswith(".tsv"):
                raw_df = pd.read_csv(path, sep="\t", header=None if "liar" in path.lower() or os.path.basename(path).lower() in ("train.tsv", "valid.tsv", "test.tsv") else 0)
            else:
                raw_df = pd.read_csv(path)
            norm_df = _standardize_dataframe(raw_df, path)
            frames.append(norm_df)
            print(f"[+] Merged {os.path.basename(path)}: {len(norm_df)} normalized samples")
        except Exception as e:
            print(f"[!] Skipped {os.path.basename(path)}: {e}")

    if not frames:
        raise RuntimeError("No valid datasets could be loaded.")

    df = pd.concat(frames, ignore_index=True).drop_duplicates(subset=["text"]).reset_index(drop=True)
    X = df["text"].astype(str)
    y = df["label"].values

    print(f"[+] Loaded {len(df)} unified authentic & debunked samples (Real: {sum(y == 1)}, Fake: {sum(y == 0)})")
    return X, y

def train(data_path, output_dir):
    X, y = load_dataset(data_path)

    test_size = 0.2 if len(X) >= 50 else 0.25
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=test_size, random_state=42, stratify=y
    )

    print("\n[*] Constructing Multi-Branch Deep Feature Engineering Pipeline:")
    print("    |-- Branch 1: Sublinear Word N-Grams (1-3 ngrams, max 30,000 features)")
    print("    |-- Branch 2: Character N-Grams (3-5 char ngrams, max 15,000 features for typos & morphology)")
    print("    \\-- Branch 3: 12-Dimensional Deep Linguistic & Stylometric Extractor")

    feature_union = FeatureUnion([
        ('word_tfidf', TfidfVectorizer(
            ngram_range=(1, 3),
            max_features=30000,
            sublinear_tf=True,
            min_df=2,
            stop_words="english"
        )),
        ('char_tfidf', TfidfVectorizer(
            analyzer='char_wb',
            ngram_range=(3, 5),
            max_features=15000,
            sublinear_tf=True,
            min_df=2
        )),
        ('linguistic', LinguisticFeatureExtractor())
    ])

    print("\n[*] Constructing Advanced Soft-Voting Ensemble Classifier:")
    print("    |-- Model A: Calibrated Linear Support Vector Classifier (LinearSVC with Platt Scaling, weight=2)")
    print("    |-- Model B: Balanced L2-Regularized Logistic Regression (C=3.0, weight=2)")
    print("    |-- Model C: Complement Naive Bayes (alpha=0.3, weight=1)")
    print("    \\-- Model D: Calibrated Stochastic Gradient Descent (SGDClassifier with modified huber, weight=2)")

    model_svc = CalibratedClassifierCV(
        estimator=LinearSVC(C=1.0, max_iter=3000, random_state=42),
        cv=3
    )
    model_lr = LogisticRegression(
        C=3.0,
        max_iter=2500,
        class_weight="balanced",
        random_state=42
    )
    model_cnb = ComplementNB(alpha=0.3, norm=True)
    model_sgd = CalibratedClassifierCV(
        estimator=SGDClassifier(loss='modified_huber', penalty='l2', alpha=1e-4, max_iter=2500, random_state=42),
        cv=3
    )

    ensemble = VotingClassifier(
        estimators=[
            ('svc', model_svc),
            ('lr', model_lr),
            ('cnb', model_cnb),
            ('sgd', model_sgd)
        ],
        voting='soft',
        weights=[2, 2, 1, 2]
    )

    pipeline = Pipeline([
        ('features', feature_union),
        ('clf', ensemble)
    ])

    # Perform 5-Fold Stratified Cross Validation on Training Set
    print("\n[*] Running 5-Fold Stratified Cross-Validation on Training Corpus...")
    skf = StratifiedKFold(n_splits=5, shuffle=True, random_state=42)
    cv_scores = cross_val_score(pipeline, X_train, y_train, cv=skf, scoring='accuracy')
    print(f"[+] 5-Fold CV Accuracy: {cv_scores.mean() * 100:.2f}% (+/- {cv_scores.std() * 100:.2f}%)")

    # Fit Full Pipeline on Training Data
    print("[*] Training final ensemble model pipeline...")
    pipeline.fit(X_train, y_train)

    # Evaluation on Held-Out Test Set
    test_preds = pipeline.predict(X_test)
    test_proba = pipeline.predict_proba(X_test)[:, 1]

    acc = accuracy_score(y_test, test_preds)
    f1 = f1_score(y_test, test_preds)
    precision = precision_score(y_test, test_preds)
    recall = recall_score(y_test, test_preds)
    roc_auc = roc_auc_score(y_test, test_proba)
    brier = brier_score_loss(y_test, test_proba)
    cm = confusion_matrix(y_test, test_preds)

    print("\n" + "=" * 60)
    print("ADVANCED PYTHON AI EVALUATION BENCHMARK")
    print("=" * 60)
    print(f"Overall Test Accuracy:       {acc * 100:.2f}%")
    print(f"ROC-AUC Score:               {roc_auc * 100:.2f}%")
    print(f"F1-Score (Harmonic Mean):    {f1 * 100:.2f}%")
    print(f"Precision:                   {precision * 100:.2f}%")
    print(f"Recall (Sensitivity):        {recall * 100:.2f}%")
    print(f"Brier Calibration Loss:      {brier:.4f}")
    print("\nConfusion Matrix:")
    print(f"  True Negatives (Fake identified as Fake): {cm[0][0]}")
    print(f"  False Positives (Fake flagged as Real):   {cm[0][1]}")
    print(f"  False Negatives (Real flagged as Fake):   {cm[1][0]}")
    print(f"  True Positives (Real identified as Real): {cm[1][1]}")
    print("\nDetailed Classification Breakdown:")
    print(classification_report(y_test, test_preds, target_names=["Fake News (0)", "Real News (1)"], zero_division=0))
    print("=" * 60)

    # Serialize Artifact
    pipeline_path = os.path.join(output_dir, "model.joblib")
    joblib.dump(pipeline, pipeline_path, compress=3)
    print(f"\n[+] Successfully saved compressed advanced AI model pipeline to:")
    print(f"    --> {pipeline_path} ({os.path.getsize(pipeline_path) / 1024:.1f} KB)")

    metrics_path = os.path.join(output_dir, "training_metrics.json")
    metrics_data = {
        "dataset_size": len(X),
        "train_size": len(X_train),
        "test_size": len(X_test),
        "cv_accuracy_mean": round(float(cv_scores.mean() * 100), 2),
        "cv_accuracy_std": round(float(cv_scores.std() * 100), 2),
        "test_accuracy": round(float(acc * 100), 2),
        "roc_auc": round(float(roc_auc * 100), 2),
        "f1_score": round(float(f1 * 100), 2),
        "precision": round(float(precision * 100), 2),
        "recall": round(float(recall * 100), 2),
        "brier_score": round(float(brier), 4),
        "confusion_matrix": {
            "true_negatives": int(cm[0][0]),
            "false_positives": int(cm[0][1]),
            "false_negatives": int(cm[1][0]),
            "true_positives": int(cm[1][1])
        }
    }
    with open(metrics_path, "w", encoding="utf-8") as f:
        json.dump(metrics_data, f, indent=2)
    print(f"[+] Saved evaluation metrics to: {metrics_path}")

if __name__ == "__main__":
    args = parse_args()
    train(args.data, args.output_dir)
